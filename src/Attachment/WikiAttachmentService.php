<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Attachment;

use DateTimeImmutable;
use finfo;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Event\WikiAttachmentEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Port\Internal\WikiAttachmentLimitsProviderInterface;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiAttachmentRepository;
use Nowo\WikiBundle\Repository\WikiAttachmentRepositoryInterface;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\User\WikiUserReferenceResolverInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function bin2hex;
use function fclose;
use function filesize;
use function fopen;
use function hash_file;
use function in_array;
use function is_resource;
use function mb_substr;
use function pathinfo;
use function preg_replace;
use function random_bytes;
use function strtolower;
use function trim;

use const FILEINFO_MIME_TYPE;
use const PATHINFO_EXTENSION;

/**
 * Stores, deletes and cleans up page attachments (1.9). Authorization is the caller's job (the controller asks the
 * space checker before calling it).
 */
final readonly class WikiAttachmentService
{
    /**
     * @param WikiAttachmentRepositoryInterface $attachmentRepository attachment rows
     * @param WikiAttachmentStorageInterface $storage private bytes storage
     * @param WikiAttachmentScannerInterface $scanner pre-store scanner
     * @param WikiAttachmentLimitsProviderInterface $limitsProvider limits per space
     * @param EventDispatcherInterface $eventDispatcher dispatcher of the attachment events
     * @param LoggerInterface|null $logger logger (defaults to a NullLogger)
     * @param WikiUserReferenceResolverInterface|null $users 1.27: the stored uploader for a non-entity user
     */
    public function __construct(
        private WikiAttachmentRepositoryInterface $attachmentRepository,
        private WikiAttachmentStorageInterface $storage,
        private WikiAttachmentScannerInterface $scanner,
        private WikiAttachmentLimitsProviderInterface $limitsProvider,
        private EventDispatcherInterface $eventDispatcher,
        ?LoggerInterface $logger = null,
        private ?WikiUserReferenceResolverInterface $users = null,
        private ?WikiTransactionRunner $runner = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    private LoggerInterface $logger;

    /**
     * Validates and stores an uploaded file for the page; nothing is stored when it is refused.
     *
     * @param WikiPage $page page the file is uploaded to
     * @param string $path local path of the uploaded file
     * @param string $originalName client file name (sanitized here)
     * @param object|null $actor user who uploads it
     * @param bool $announce 2.15: false for the import port (no {@see WikiEvents::ATTACHMENT_UPLOADED}, so no host
     *                       listener announces an imported file)
     * @param (callable(WikiAttachment): void)|null $inUnit 2.15 (audit ZQS-L4), for the import port: called inside the
     *                                                      unit that stores the row, after the space lock and the quota
     *                                                      check and before the row is written (re-checks the space and
     *                                                      the page, persists its mapping, flushed with the row); what it
     *                                                      throws rolls the unit back and deletes the stored file
     *
     * @throws WikiAttachmentRejectedException when a limit, the allowlist or the scanner refuses the file
     *
     * @return WikiAttachment the stored attachment
     */
    public function upload(WikiPage $page, string $path, string $originalName, ?object $actor = null, bool $announce = true, ?callable $inUnit = null): WikiAttachment
    {
        // 2.0 (W1-2): a wiki row your manager loaded is loaded again by id in the wiki's private manager.
        $page   = $this->runner?->attach($page) ?? $page;
        $space  = $page->getSpace();
        $limits = $this->limitsProvider->limits($space);
        $size   = (int) @filesize($path);
        $name   = self::sanitizeName($originalName);

        if ($size <= 0) {
            throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::EMPTY);
        }

        if ($size > $limits->maxFileBytes) {
            throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::TOO_LARGE);
        }

        if ($this->attachmentRepository->sumSizeBySpace($space) + $size > $limits->maxSpaceBytes) {
            throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::QUOTA_EXCEEDED);
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $accepted  = $limits->allowedTypes[$extension] ?? null;
        if ($accepted === null) {
            throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::TYPE_NOT_ALLOWED);
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, $accepted, true)) {
            throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::TYPE_MISMATCH);
        }

        $reason = $this->scanner->scan($path, $mime, $name);
        if ($reason !== null) {
            throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::SCANNER, $reason);
        }

        $key    = $space->getId() . '/' . bin2hex(random_bytes(16));
        $stream = @fopen($path, 'r');
        if (!is_resource($stream)) {
            // @codeCoverageIgnoreStart
            throw new RuntimeException('Unable to read the uploaded file.');
            // @codeCoverageIgnoreEnd
        }

        try {
            $this->storage->write($key, $stream);
        } finally {
            fclose($stream);
        }

        $attachment = new WikiAttachment($page, $space, $name, $key, $mime, $size, (string) hash_file('sha256', $path), $actor !== null ? ($this->users?->reference($actor) ?? $actor) : null);

        try {
            if ($this->runner instanceof WikiTransactionRunner) {
                // 1.37: the space quota again under the space lock: two uploads at once no longer both fit in the room
                // that was left for one.
                $runner = $this->runner;
                // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
                $runner->run(function () use ($space, $size, $limits, $attachment, $inUnit): void {
                    $this->runner?->lockSpace($space);
                    // Audit QN-L3: a locking read on MySQL, so a caller's older snapshot cannot hide an upload.
                    $used = $this->attachmentRepository instanceof DoctrineOrmWikiAttachmentRepository ? $this->attachmentRepository->sumSizeBySpaceForUpdate($space) : $this->attachmentRepository->sumSizeBySpace($space);
                    if ($used + $size > $limits->maxSpaceBytes) {
                        throw new WikiAttachmentRejectedException(WikiAttachmentRejectedException::QUOTA_EXCEEDED);
                    }
                    // 2.15: the import port's checks under the locks, before the row is written (a page deleted meanwhile is
                    // refused by the callback, not by the foreign key).
                    if ($inUnit !== null) {
                        $inUnit($attachment);
                    }
                    $this->attachmentRepository->save($attachment);
                });
            } else {
                // Without the runner there is no unit to roll back: the callback runs first here too, so a refusal stores
                // nothing.
                if ($inUnit !== null) {
                    $inUnit($attachment);
                }
                $this->attachmentRepository->save($attachment);
            }
        } catch (Throwable $exception) {
            $this->storage->delete($key);

            throw $exception;
        }

        $this->logger->info('Wiki attachment uploaded.', [
            'bundle' => 'nowo_wiki',
            'action' => 'attachment_upload',
            'space'  => $space->getSlug(),
            'page'   => $page->getSlug(),
            'size'   => $size,
            'mime'   => $mime,
        ]);
        if ($announce) {
            $this->eventDispatcher->dispatch(new WikiAttachmentEvent($attachment, $actor), WikiEvents::ATTACHMENT_UPLOADED);
        }

        return $attachment;
    }

    /**
     * Deletes the attachment row and its file.
     *
     * @param WikiAttachment $attachment attachment to delete
     * @param object|null $actor user who deletes it (null for maintenance)
     */
    public function delete(WikiAttachment $attachment, ?object $actor = null): void
    {
        // 2.0 (W1-2): a wiki row your manager loaded is loaded again by id in the wiki's private manager.
        $attachment = $this->runner?->attach($attachment) ?? $attachment;
        // @igor-ignore - Repository call (Doctrine remove + flush of a request-scoped entity); no service state.
        $this->attachmentRepository->remove($attachment);
        $this->storage->delete($attachment->getStorageKey());
        $this->eventDispatcher->dispatch(new WikiAttachmentEvent($attachment, $actor), WikiEvents::ATTACHMENT_DELETED);
    }

    /**
     * Opens the bytes of an attachment; the caller closes the stream.
     *
     * @return resource readable stream
     */
    public function openStream(WikiAttachment $attachment): mixed
    {
        return $this->storage->readStream($attachment->getStorageKey());
    }

    /**
     * Deletes attachments uploaded before the date that no revision of their page references (orphans).
     * Attachments referenced by any revision, current or old, are kept (a restore needs them).
     *
     * @param DateTimeImmutable $uploadedBefore only attachments older than this are considered
     *
     * @return int number of attachments deleted
     */
    public function purgeOrphans(DateTimeImmutable $uploadedBefore): int
    {
        $deleted = 0;
        foreach ($this->attachmentRepository->findUploadedBefore($uploadedBefore) as $attachment) {
            if ($this->attachmentRepository->isReferencedByPageRevisions($attachment->getPage(), $attachment->getId())) {
                continue;
            }

            $this->delete($attachment);
            ++$deleted;
        }

        return $deleted;
    }

    /**
     * Removes stored files that no attachment row points to (e.g. after a page or space was deleted).
     *
     * @return int number of files removed
     */
    public function purgeStrayFiles(): int
    {
        $removed = 0;
        foreach ($this->storage->keys() as $key) {
            if (!$this->attachmentRepository->existsByStorageKey($key)) {
                $this->storage->delete($key);
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * Keeps a safe display name: no path, no control characters, at most 255 characters.
     */
    public static function sanitizeName(string $name): string
    {
        $name = (string) preg_replace('#^.*[/\\\\]#', '', $name);
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F"]+/u', '', $name), " .\t");

        return $name === '' ? 'file' : mb_substr($name, 0, 255);
    }
}
