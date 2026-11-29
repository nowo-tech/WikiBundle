<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Nowo\WikiBundle\Doctrine\WikiEntityManagerProvider;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;

use function array_values;
use function in_array;
use function mb_strtolower;
use function min;
use function str_replace;
use function trim;

/**
 * 2.3 (`published_spaces`): the one public rule, in SQL, for every public read. A space is public when it is published,
 * not archived and not being purged, and its owner is the scope's (compared again byte for byte after the query: a
 * case-insensitive collation could match a look-alike owner id or slug). A page is public when its space is, it is
 * marked published, not archived (a trashed page is archived) and has a current revision (never saved: a draft).
 *
 * @internal the read model, search and public render use it; hosts use the ports
 */
final readonly class WikiPublishedPages
{
    /** Rows read at most per search query. */
    public const MAX_ROWS = 200;

    public function __construct(private EntityManagerInterface|WikiEntityManagerProvider $entityManager)
    {
    }

    /**
     * The scope's public spaces, by name.
     *
     * @return list<WikiSpace>
     */
    public function spaces(WikiPublishedScope $scope): array
    {
        /** @var list<WikiSpace> $rows */
        $rows = $this->spaceQuery($scope)->orderBy('s.name', 'ASC')->addOrderBy('s.slug', 'ASC')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($rows as $space) {
            if ($space->getOwnerScopeId() === $scope->ownerScopeId) {
                $kept[] = $space;
            }
        }

        return $kept;
    }

    /** A public space of the scope by its slug, or null. */
    public function space(WikiPublishedScope $scope, string $slug): ?WikiSpace
    {
        if ($slug === '') {
            return null;
        }
        /** @var list<WikiSpace> $rows */
        $rows = $this->spaceQuery($scope)->andWhere('s.slug = :slug')->setParameter('slug', $slug)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($rows as $space) {
            if ($space->getOwnerScopeId() === $scope->ownerScopeId && $space->getSlug() === $slug) {
                return $space;
            }
        }

        return null;
    }

    /**
     * The public pages of a public space, in tree order (position, then slug).
     *
     * @return list<WikiPage>
     */
    public function pages(WikiSpace $space): array
    {
        /** @var list<WikiPage> $pages */
        $pages = $this->pageQuery()->andWhere('p.space = :space')->setParameter('space', $space)
            ->orderBy('p.position', 'ASC')->addOrderBy('p.slug', 'ASC')->addOrderBy('p.id', 'ASC')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $pages;
    }

    /** A public page of a public space by its slug, or null. */
    public function page(WikiSpace $space, string $slug): ?WikiPage
    {
        if ($slug === '') {
            return null;
        }
        /** @var list<WikiPage> $pages */
        $pages = $this->pageQuery()->andWhere('p.space = :space')->andWhere('p.slug = :slug')
            ->setParameter('space', $space)->setParameter('slug', $slug)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($pages as $page) {
            if ($page->getSlug() === $slug) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Audit ZEM-v-L2: the public pages of these public spaces with one of these slugs, in one query (the caller pairs
     * them with their spaces; slugs compared again byte for byte).
     *
     * @param list<WikiSpace> $spaces
     * @param list<string> $slugs
     *
     * @return list<WikiPage>
     */
    public function pagesBySlugs(array $spaces, array $slugs): array
    {
        if ($spaces === [] || $slugs === []) {
            return [];
        }
        /** @var list<WikiPage> $pages */
        $pages = $this->pageQuery()->andWhere('p.space IN (:spaces)')->andWhere('p.slug IN (:slugs)')
            ->setParameter('spaces', $spaces)->setParameter('slugs', $slugs)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($pages as $page) {
            if (in_array($page->getSlug(), $slugs, true)) {
                $kept[] = $page;
            }
        }

        return $kept;
    }

    /**
     * Audit ZEM-L2: a page of the space by id, read again from the database (whatever the identity map holds: in worker
     * mode another worker may have renamed, unpublished or trashed it), public or not; null when it is gone or elsewhere.
     */
    public function fresh(WikiSpace $space, string $id): ?WikiPage
    {
        /** @var list<WikiPage> $pages */
        $pages = $this->manager()->createQueryBuilder()
            ->select('p')
            ->from(WikiPage::class, 'p')
            ->where('p.id = :id')
            ->andWhere('p.space = :space')
            ->setParameter('id', $id)
            ->setParameter('space', $space)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($pages as $page) {
            if ($page->getId() === $id) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The public pages among these ids whose space is a public space of the scope (page links of a public render).
     *
     * @param list<string> $ids
     *
     * @return array<string, WikiPage> page id => page
     */
    public function pagesByIds(WikiPublishedScope $scope, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<WikiPage> $pages */
        $pages = $this->scopedPageQuery($scope)->andWhere('p.id IN (:ids)')->setParameter('ids', array_values($ids))
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $found = [];
        foreach ($pages as $page) {
            if (in_array($page->getId(), $ids, true) && $page->getSpace()->getOwnerScopeId() === $scope->ownerScopeId) {
                $found[$page->getId()] = $page;
            }
        }

        return $found;
    }

    /**
     * Public pages of the scope's public spaces whose title (`$titlesOnly`) or title / current text contains `$text`
     * (literally, case-insensitive), with the current revision's columns, in id order.
     *
     * @param list<WikiSpace> $spaces public spaces of the scope (from {@see self::spaces()} or {@see self::space()})
     *
     * @return list<array{0: WikiPage, contentHtml: string|null, contentText: string|null, contentMarkdown: string|null}>
     */
    public function matching(array $spaces, string $text, bool $titlesOnly, int $limit): array
    {
        $text = trim($text);
        if ($text === '' || $spaces === [] || $limit < 1) {
            return [];
        }
        $like    = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)) . '%';
        $builder = $this->pageQuery()
            ->addSelect('r.contentHtml AS contentHtml', 'r.contentText AS contentText', 'r.contentMarkdown AS contentMarkdown')
            ->innerJoin('p.currentRevision', 'r')
            ->andWhere('p.space IN (:spaces)')
            ->andWhere($titlesOnly
                ? "LOWER(p.title) LIKE :q ESCAPE '!'"
                : "LOWER(p.title) LIKE :q ESCAPE '!' OR LOWER(r.contentText) LIKE :q ESCAPE '!' OR (r.contentText IS NULL AND LOWER(r.contentHtml) LIKE :q ESCAPE '!')")
            ->setParameter('spaces', $spaces)
            ->setParameter('q', $like)
            ->orderBy('p.id', 'ASC')
            ->setMaxResults(min($limit, self::MAX_ROWS));

        /** @var list<array{0: WikiPage, contentHtml: string|null, contentText: string|null, contentMarkdown: string|null}> $rows */
        // @igor-ignore - A query builder made for this call by pageQuery(), never a shared service.
        $rows = $builder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $rows;
    }

    /** Whether the page is public now (its space included), whatever owner. */
    public static function isPublic(WikiPage $page): bool
    {
        $space = $page->getSpace();

        return $page->isPublished() && !$page->isArchived() && $page->getCurrentRevision() instanceof WikiPageRevision
            && $space->isPublished() && !$space->isArchived() && !$space->getPurgeStartedAt() instanceof DateTimeImmutable;
    }

    private function spaceQuery(WikiPublishedScope $scope): QueryBuilder
    {
        return $this->manager()->createQueryBuilder()
            ->select('s')
            ->from(WikiSpace::class, 's')
            ->where('s.ownerScopeType = :type')
            ->andWhere('s.ownerScopeId = :owner')
            ->andWhere('s.publishedAt IS NOT NULL')
            ->andWhere('s.archivedAt IS NULL')
            ->andWhere('s.purgeStartedAt IS NULL')
            ->setParameter('type', $scope->ownerScopeType->value)
            ->setParameter('owner', $scope->ownerScopeId);
    }

    /** Public pages (the space conditions joined), any owner: callers narrow to one space of the scope. */
    private function pageQuery(): QueryBuilder
    {
        return $this->manager()->createQueryBuilder()
            ->select('p')
            ->from(WikiPage::class, 'p')
            ->innerJoin('p.space', 'ps')
            ->where('p.publishedAt IS NOT NULL')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.currentRevision IS NOT NULL')
            ->andWhere('ps.publishedAt IS NOT NULL')
            ->andWhere('ps.archivedAt IS NULL')
            ->andWhere('ps.purgeStartedAt IS NULL');
    }

    private function scopedPageQuery(WikiPublishedScope $scope): QueryBuilder
    {
        return $this->pageQuery()
            ->andWhere('ps.ownerScopeType = :type')
            ->andWhere('ps.ownerScopeId = :owner')
            ->setParameter('type', $scope->ownerScopeType->value)
            ->setParameter('owner', $scope->ownerScopeId);
    }

    private function manager(): EntityManagerInterface
    {
        return $this->entityManager instanceof WikiEntityManagerProvider ? $this->entityManager->get() : $this->entityManager;
    }
}
