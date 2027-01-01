<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Doctrine\DBAL\Connection;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccess;
use Nowo\WikiBundle\QuickAccess\WikiReadablePageLink;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function array_map;
use function assert;
use function is_string;

/**
 * 2.18 (#601, REQ-RUNTIME-002): {@see WikiQuickAccess::readablePages()} from one booted kernel, twice and more, with the
 * viewer's access and the rows changed between the calls (the host's grants, a page hidden, a page archived and renamed
 * and a space moved to another owner by plain SQL, so the kernel's managers still hold the old objects): every call answers the current state, as in a
 * FrankenPHP worker that never resets its services.
 */
final class WikiReadablePagesWorkerTest extends ApiTestCase
{
    /** @var array<string, mixed> */
    protected static array $wikiConfig = ['favourites' => ['enabled' => true], 'space_scope' => 'user'];

    public function testEveryCallOnOneKernelAnswersTheCurrentAccess(): void
    {
        $em    = $this->em();
        $notes = new WikiSpace('ana-notes', 'Ana notes', WikiSpaceOwnerScope::User, 'u-ana');
        $ops   = new WikiSpace('ana-ops', 'Ana ops', WikiSpaceOwnerScope::User, 'u-ana');
        $em->persist($notes);
        $em->persist($ops);
        $em->flush();
        ApiTestHost::$grants['u-ana'] = ['ana-notes' => ApiTestHost::all(), 'ana-ops' => ApiTestHost::all()];
        $parent                       = $this->page($notes, 'Parent', '# Parent');
        $child                        = $this->page($notes, 'Child', '# Child', $parent);
        $other                        = $this->page($ops, 'Runbook', '# Runbook');
        $ids                          = [$child->getId(), $other->getId(), $parent->getId()];
        $tokens                       = self::getContainer()->get('security.token_storage');
        assert($tokens instanceof TokenStorageInterface);
        $tokens->setToken(new UsernamePasswordToken($this->ana, 'main', $this->ana->getRoles()));
        $quick = self::getContainer()->get(WikiQuickAccess::class);
        assert($quick instanceof WikiQuickAccess);

        $first = $quick->readablePages($this->ana, $ids);
        self::assertSame(['Child', 'Runbook', 'Parent'], $this->titles($first));
        self::assertSame(['Ana notes', 'Ana ops', 'Ana notes'], array_map(static fn (WikiReadablePageLink $link): string => $link->spaceTitle, $first));

        // Between the requests: Ana loses the ops space, the parent is hidden, another request renames the child
        // (plain SQL: the kernel's managers keep the old title).
        ApiTestHost::$grants['u-ana']['ana-ops'] = [];
        ApiTestHost::$hiddenPages                = [$parent->getSlug()];
        $this->sql('UPDATE ' . $this->table('nowo_wiki.pages_table') . ' SET title = ? WHERE id = ?', ['Child renamed', $child->getId()]);
        self::assertSame([], $this->titles($quick->readablePages($this->ana, $ids)));

        ApiTestHost::$hiddenPages = [];
        self::assertSame(['Child renamed', 'Parent'], $this->titles($quick->readablePages($this->ana, $ids)));
        $this->sql('UPDATE ' . $this->table('nowo_wiki.pages_table') . ' SET archived_at = ? WHERE id = ?', ['2026-12-31 10:00:00', $parent->getId()]);
        self::assertSame(['Child renamed'], $this->titles($quick->readablePages($this->ana, $ids)));

        // Access back: the same service answers it at once; the space moved to another owner is gone at once.
        ApiTestHost::$grants['u-ana']['ana-ops'] = ApiTestHost::all();
        self::assertSame(['Child renamed', 'Runbook'], $this->titles($quick->readablePages($this->ana, $ids)));
        $this->sql('UPDATE ' . $this->table('nowo_wiki.spaces_table') . ' SET owner_scope_id = ? WHERE id = ?', ['u-bob', $ops->getId()]);
        self::assertSame(['Child renamed'], $this->titles($quick->readablePages($this->ana, $ids)));
    }

    /**
     * @param list<WikiReadablePageLink> $links
     *
     * @return list<string>
     */
    private function titles(array $links): array
    {
        return array_map(static fn (WikiReadablePageLink $link): string => $link->title, $links);
    }

    private function table(string $parameter): string
    {
        $table = self::getContainer()->getParameter($parameter);
        assert(is_string($table));

        return $table;
    }

    /**
     * @param list<string> $parameters
     */
    private function sql(string $statement, array $parameters): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        assert($connection instanceof Connection);
        self::assertSame(1, (int) $connection->executeStatement($statement, $parameters));
    }
}
