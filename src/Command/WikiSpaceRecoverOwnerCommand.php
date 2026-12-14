<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Command;

use InvalidArgumentException;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Space\WikiSpaceAccessMode;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function is_string;
use function mb_strlen;
use function sprintf;
use function trim;

/**
 * 2.7 (WK-CREATOR-ONLY, `creator_only.enabled`): the instance operator's only way back into a creator-only space whose
 * creator is gone (left the scope, deleted) — there is no automatic hand-over — and the way to name the creator of a
 * space created before 2.7. Names the new creator by user id; the mode is left as it is. It asks for an explicit
 * confirmation (type the space id; `--confirm=<space id>` without a terminal), needs a `--reason`, writes a warning to
 * the `nowo_wiki` log and dispatches `nowo_wiki.space.access_changed` (`owner_recovered`, with the previous and the
 * new creator and the reason), so the host's audit and notifications see it.
 *
 * Exit codes: 0 (`SUCCESS`) the creator was named; 2 (`INVALID`) no `--reason`, or one over
 * {@see WikiSpaceAccessMode::MAX_REASON_LENGTH} characters; 1 (`FAILURE`) an invalid user id, an unknown space, no
 * confirmation, or a space id the service refuses. Nothing is written unless it exits 0.
 */
#[AsCommand(
    name: 'wiki:space:recover-owner',
    description: 'Name another creator of a wiki space (the recovery of a creator-only space; audited)',
)]
final class WikiSpaceRecoverOwnerCommand extends Command
{
    public function __construct(
        private readonly WikiSpaceAccessMode $mode,
        private readonly WikiSpaceRepositoryInterface $spaces,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('space', InputArgument::REQUIRED, 'Space id (a lowercase UUID)')
            ->addArgument('user', InputArgument::REQUIRED, 'Id of the new creator (as the host user id the wiki stores)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why (kept in the event and the log)')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'The space id again, to confirm without a terminal');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $spaceId = (string) $input->getArgument('space');
        $userId  = (string) $input->getArgument('user');
        $reason  = $input->getOption('reason');
        if (!is_string($reason) || trim($reason) === '') {
            $io->error('Give the reason of the recovery with --reason.');

            return Command::INVALID;
        }
        if (mb_strlen($reason, 'UTF-8') > WikiSpaceAccessMode::MAX_REASON_LENGTH) {
            $io->error(sprintf('The reason is at most %d characters.', WikiSpaceAccessMode::MAX_REASON_LENGTH));

            return Command::INVALID;
        }
        if (!WikiStoredUserRef::isValid($userId)) {
            $io->error('Invalid user id: no leading or trailing whitespace, control or format characters, at most 128 characters.');

            return Command::FAILURE;
        }

        $space = $this->spaces->findById($spaceId);
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId) {
            $io->error(sprintf('Space "%s" not found.', $spaceId));

            return Command::FAILURE;
        }
        $io->writeln(sprintf('Space %s: creator %s, creator-only %s. New creator: %s.', $spaceId, $space->getCreatorId() ?? '(unknown)', $space->isCreatorOnly() ? 'on' : 'off', $userId));

        $confirm = $input->getOption('confirm');
        if (!is_string($confirm)) {
            $confirm = $input->isInteractive() ? $io->ask('Type the space id to confirm') : null;
        }
        if ($confirm !== $spaceId) {
            $io->error('Not confirmed: nothing was changed.');

            return Command::FAILURE;
        }

        try {
            $after = $this->mode->recoverOwner($spaceId, $userId, $reason);
        } catch (InvalidArgumentException|WikiSpaceNotFoundException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('Space %s now has creator %s (creator-only %s).', $after->id, (string) $after->creatorId, $after->creatorOnly ? 'on' : 'off'));

        return Command::SUCCESS;
    }
}
