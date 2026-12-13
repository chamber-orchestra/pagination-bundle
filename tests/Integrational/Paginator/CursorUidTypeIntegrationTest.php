<?php

declare(strict_types=1);

namespace Tests\Integrational\Paginator;

use ChamberOrchestra\PaginationBundle\Pagination\CursorPagination;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationConfigBuilder;
use ChamberOrchestra\PaginationBundle\Pagination\Type\Resolved\ResolvedPaginationType;
use ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\Article;
use Tests\Fixtures\Entity\Post;

/**
 * Binary UID columns (Symfony UlidType/UuidType): the cursor must be bound with the column's DBAL type.
 * Run with PAGINATION_TEST_DB_URL (PostgreSQL) to prove the binary comparison; SQLite is the default.
 */
final class CursorUidTypeIntegrationTest extends TestCase
{
    private const TOTAL = 10;
    private const LIMIT = 3;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        foreach (['ulid', 'uuid'] as $kind) {
            foreach (['ASC', 'DESC'] as $dir) {
                yield $kind.' '.$dir => [$kind, $dir];
            }
        }
    }

    #[DataProvider('cases')]
    public function testWalkForwardAndBackVisitsEveryRowOnce(string $kind, string $dir): void
    {
        [$em, $class, $expected] = $this->seed($kind, $dir);
        $paginator = new CursorQueryPaginator();
        $options = [
            'cursor_field' => 'e.id',
            'cursor_getter' => static fn (object $e): mixed => $e->getId(),
        ];

        $forward = [];
        $cursor = null;
        $last = null;
        $guard = 0;
        do {
            $pagination = $this->pagination($cursor);
            $rows = $this->page($paginator, $em, $class, $dir, $pagination, $options);
            $this->assertNotSame([], $rows, 'page '.$guard.' must not be empty');
            \array_push($forward, ...$rows);
            $last = $pagination;
            $cursor = $pagination->getNextCursor();
        } while (null !== $cursor && ++$guard < 20);

        $this->assertSame($expected, $forward);

        // now back from the last page
        $backPages = [$rows];
        $cursor = $last->getPreviousCursor();
        $guard = 0;
        while (null !== $cursor && ++$guard < 20) {
            $pagination = $this->pagination($cursor);
            $rows = $this->page($paginator, $em, $class, $dir, $pagination, $options);
            $this->assertNotSame([], $rows);
            \array_unshift($backPages, $rows);
            $cursor = $pagination->getPreviousCursor();
        }

        $this->assertSame($expected, \array_merge(...$backPages));
        $this->assertCount(self::TOTAL, \array_unique($expected));
    }

    /**
     * @return array{EntityManager, class-string, list<string>}
     */
    private function seed(string $kind, string $dir): array
    {
        if ('ulid' === $kind) {
            $em = DoctrineTestHelper::createEntityManagerWithUlid();
            $class = Article::class;
            for ($i = 1; $i <= self::TOTAL; ++$i) {
                $em->persist(new Article('a'.$i, new Ulid(\sprintf('01000000000000000000000%03d', $i))));
            }
        } else {
            $em = DoctrineTestHelper::createEntityManagerWithUuid();
            $class = Post::class;
            for ($i = 1; $i <= self::TOTAL; ++$i) {
                $em->persist(new Post('p'.$i, Uuid::fromString(\sprintf('00000000-0000-7000-8000-%012d', $i * 7))));
            }
        }
        $em->flush();
        $em->clear();

        $titles = [];
        for ($i = 1; $i <= self::TOTAL; ++$i) {
            $titles[] = ('ulid' === $kind ? 'a' : 'p').$i;
        }

        return [$em, $class, 'DESC' === $dir ? \array_reverse($titles) : $titles];
    }

    private function pagination(?string $cursor): CursorPagination
    {
        $config = new PaginationConfigBuilder($this->createStub(ResolvedPaginationType::class), 'cursor', null === $cursor ? [] : ['cursor' => $cursor]);
        $config->setLimit(self::LIMIT)->setCursor(true);

        return new CursorPagination($config);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string> titles
     */
    private function page(CursorQueryPaginator $paginator, EntityManager $em, string $class, string $dir, CursorPagination $pagination, array $options): array
    {
        $qb = $em->createQueryBuilder()->select('e')->from($class, 'e')->orderBy('e.id', $dir);
        $rows = $paginator->paginate($qb, $pagination, $options);

        return \array_map(static fn (object $e): string => $e->getTitle(), $rows);
    }
}
