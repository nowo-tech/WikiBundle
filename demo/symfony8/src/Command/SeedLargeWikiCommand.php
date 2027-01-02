<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Service\WikiPageService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * 2.19 demo: a "Large" wiki of the demo user with 2,000 pages (20 top-level pages × 9 children × 10 grandchildren
 * by default) to try the lazy page tree (tree.lazy): the sidebar renders the open part only.
 */
#[AsCommand(name: 'app:wiki:seed-large', description: 'Seed a 2,000-page "Large" wiki for the lazy page tree')]
final class SeedLargeWikiCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WikiPageService $pages,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('roots', null, InputOption::VALUE_REQUIRED, 'Top-level pages', '20')
            ->addOption('children', null, InputOption::VALUE_REQUIRED, 'Children of each top-level page', '9')
            ->addOption('grandchildren', null, InputOption::VALUE_REQUIRED, 'Children of each child', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'demo@wiki.local']);
        if (!$user instanceof User) {
            $io->error('Load the demo fixtures first (the demo user is missing).');

            return Command::FAILURE;
        }
        if ($this->em->getRepository(WikiSpace::class)->findOneBy(['slug' => 'large']) instanceof WikiSpace) {
            $io->note('The "Large" wiki exists already.');

            return Command::SUCCESS;
        }
        $space = new WikiSpace('large', 'Large', WikiSpaceOwnerScope::User, (string) $user->getId());
        $this->em->persist($space);
        $this->em->flush();

        [$roots, $children, $grandchildren] = [(int) $input->getOption('roots'), (int) $input->getOption('children'), (int) $input->getOption('grandchildren')];
        $count                              = 0;
        $io->progressStart($roots * (1 + $children * (1 + $grandchildren)));
        for ($r = 1; $r <= $roots; ++$r) {
            $root = $this->page($space, sprintf('Area %02d', $r), $user);
            for ($c = 1; $c <= $children; ++$c) {
                $child = $this->page($space, sprintf('Area %02d · Topic %02d', $r, $c), $user, $root);
                for ($g = 1; $g <= $grandchildren; ++$g) {
                    $this->page($space, sprintf('Area %02d · Topic %02d · Note %02d', $r, $c, $g), $user, $child);
                    ++$count;
                }
                ++$count;
                $io->progressAdvance(1 + $grandchildren);
            }
            ++$count;
            $io->progressAdvance();
            // Keep the unit of work small: the pages are written, their entities are not needed any more.
            $this->em->clear();
            $space = $this->em->find(WikiSpace::class, $space->getId()) ?? $space;
            $user  = $this->em->find(User::class, $user->getId()) ?? $user;
        }
        $io->progressFinish();
        $io->success(sprintf('%d pages written in the "Large" wiki (/tools/wiki/spaces/large).', $count));

        return Command::SUCCESS;
    }

    private function page(WikiSpace $space, string $title, User $user, ?WikiPage $parent = null): WikiPage
    {
        return $this->pages->create($space, $title, '# ' . $title . "\n\nA page of the large demo wiki.", $user, $parent, null, WikiPageRevision::FORMAT_MARKDOWN);
    }
}
