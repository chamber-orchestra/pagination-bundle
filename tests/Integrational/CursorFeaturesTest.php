<?php

declare(strict_types=1);

namespace Tests\Integrational;

use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Elasticsearch\PointInTime;
use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\ExtendedCursorType;
use ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator;
use ChamberOrchestra\PaginationBundle\PagingInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\Book;
use Tests\Fixtures\Entity\CursorRecord;

final class CursorFeaturesTest extends KernelTestCase
{
    private PaginationFactory $factory;
    private PagingInterface $paging;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->factory = self::getContainer()->get(PaginationFactory::class);
        $this->paging = self::getContainer()->get('test.paging');
    }

    private function page(?string $cursor = null, bool $extended = false): mixed
    {
        return $this->factory->create($extended ? ExtendedCursorType::class : CursorType::class, ['limit' => 2, 'cursor' => $cursor]);
    }

    private function sql(): array
    {
        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['a', 'b', 'b', 'a', 'b', 'c', 'z']);

        return [$em, $em->getRepository(Book::class)->createQueryBuilder('b')->where('b.title != :skip')->setParameter('skip', 'z')->orderBy('b.id', 'ASC'), ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b) => $b->getId()]];
    }

    public function testDistinctRootPagesAndCountsWithJoin(): void
    {
        [, $qb, $opts] = $this->sql();
        $qb->innerJoin(Book::class, 'c', 'WITH', 'c.id <= 3')->setMaxResults(1)->setFirstResult(3);
        $dql = $qb->getDQL();
        self::assertSame(6, (new CursorQueryPaginator())->count($qb));
        $next = null;
        foreach ([[1, 2], [3, 4], [5, 6]] as $ids) {
            $page = $this->page($next, true);
            $rows = $this->paging->paginate($qb, $page, $opts);
            self::assertSame($ids, \array_map(static fn ($b) => $b->getId(), $rows));
            self::assertSame(6, $page->createView()->vars['elementsCount']);
            $next = $page->getNextCursor();
        }
        self::assertNull($next);
        self::assertSame($dql, $qb->getDQL());
        self::assertSame(1, $qb->getMaxResults());
        self::assertSame(3, $qb->getFirstResult());
    }

    public function testMixedOrderJoinAndBack(): void
    {
        [, $qb] = $this->sql();
        $qb->innerJoin(Book::class, 'c', 'WITH', 'c.id <= 2')->orderBy('b.title', 'DESC')->addOrderBy('b.id', 'ASC');
        $opts = ['sql_cursor' => ['composite' => true, 'distinct_joins' => true]];
        $position = null;
        foreach ([[6, 2], [3, 5], [1, 4], [3, 5], [6, 2]] as $i => $ids) {
            $page = $this->page($position, true);
            $rows = $this->paging->paginate($qb, $page, $opts);
            self::assertSame($ids, \array_map(static fn ($b) => $b->getId(), $rows));
            self::assertSame(6, $page->getElementsCount());
            $position = $i < 2 ? $page->getNextCursor() : $page->getPreviousCursor();
        }
        self::assertNull($position);
        $this->expectException(InvalidArgumentException::class);
        $this->paging->paginate($qb, $this->page(), ['cursor_field' => 'b.id', 'cursor_getter' => fn ($b) => $b->getId()]);
    }

    public function testExtendedCountCacheAndEmptyReuse(): void
    {
        [$em, $qb, $opts] = $this->sql();
        $cached = $opts + ['count_cache' => ['enabled' => true, 'key' => \bin2hex(\random_bytes(10))]];
        $page = $this->page(null, true);
        $this->paging->paginate($qb, $page, $cached);
        self::assertSame(6, $page->getElementsCount());
        DoctrineTestHelper::seedBooks($em, ['new']);
        $this->paging->paginate($qb, $page, $cached);
        self::assertSame(6, $page->getElementsCount());
        $this->paging->paginate($qb, $page, $opts + ['count_cache' => false]);
        self::assertSame(7, $page->getElementsCount());
        $qb->andWhere('b.id < 0');
        $this->paging->paginate($qb, $page, $opts);
        self::assertNull($page->getNextCursor());
        self::assertNull($page->getPreviousCursor());
        self::assertSame(0, $page->getElementsCount());
    }

    public function testSearchBackwardsAndTieBreaker(): void
    {
        $calls = 0;
        $target = new ElasticsearchSearch(['body' => ['sort' => [['rank' => 'desc']]]], static function ($params) use (&$calls) {
            $body = $params['body'];
            if (1 === ++$calls) {
                self::assertSame([['rank' => 'desc'], ['uid' => 'asc']], $body['sort']);
                self::assertSame([3, 'b'], $body['search_after']);

                return ['hits' => ['hits' => [['sort' => [3, 'c']], ['sort' => [2, 'd']], ['sort' => [2, 'e']]]]];
            }
            self::assertSame([['rank' => ['order' => 'asc', 'mode' => 'max', 'missing' => '_first']], ['uid' => ['order' => 'desc', 'mode' => 'min', 'missing' => '_first']]], $body['sort']);
            self::assertSame([3, 'c'], $body['search_after']);

            return ['hits' => ['hits' => [['sort' => [3, 'b']], ['sort' => [3, 'a']]]]];
        });
        $opts = ['elasticsearch' => ['enabled' => true, 'backward' => true, 'tie_breaker' => 'uid']];
        $page = $this->page('[3,"b"]');
        $this->paging->paginate($target, $page, $opts);
        self::assertSame('before:[3,"c"]', $page->getPreviousCursor());
        $prev = $this->page($page->getPreviousCursor());
        $rows = $this->paging->paginate($target, $prev, $opts);
        self::assertSame([[3, 'a'], [3, 'b']], \array_column(\iterator_to_array($rows), 'sort'));
        self::assertNull($prev->getPreviousCursor());
        self::assertSame('[3,"b"]', $prev->getNextCursor());
        $this->expectException(InvalidOptionsException::class);
        $this->paging->paginate($target, $prev, ['elasticsearch' => true]);
    }

    public function testPointInTimeRenewAndClose(): void
    {
        $closed = [];
        $pit = new PointInTime(static function (array $params) {
            self::assertSame(['index' => 'books', 'keep_alive' => '2m', 'routing' => 'tenant'], $params);

            return 'first';
        }, static function (string $id) use (&$closed) {
            $closed[] = $id;
        });
        $target = new ElasticsearchSearch(['index' => 'books', 'routing' => 'tenant', 'body' => ['sort' => ['rank']]], static function ($params) {
            self::assertArrayNotHasKey('index', $params);
            self::assertArrayNotHasKey('routing', $params);
            $first = !isset($params['body']['search_after']);
            self::assertSame($first ? 'first' : 'second', $params['body']['pit']['id']);
            $hits = $first ? [['sort' => [1, 1]], ['sort' => [1, 2]], ['sort' => [1, 3]]] : [['sort' => [1, 3]]];

            return ['pit_id' => $first ? 'second' : 'third', 'hits' => ['hits' => $hits]];
        }, $pit);
        $opts = ['elasticsearch' => ['enabled' => true, 'pit_scope' => 'test/user', 'pit' => true, 'pit_keep_alive' => '2m']];
        $page = $this->page();
        $this->paging->paginate($target, $page, $opts);
        self::assertSame('second', $pit->id());
        $this->paging->paginate($target, $this->page($page->getNextCursor()), $opts);
        $pit->close();
        self::assertSame(['third'], $closed);
        self::assertNull($pit->id());
    }

    public function testAmbiguousBoundaryIsRejected(): void
    {
        $target = new ElasticsearchSearch(['body' => ['sort' => ['rank']]], static fn () => ['hits' => ['hits' => \array_fill(0, 3, ['sort' => [2]])]]);
        $this->expectException(\UnexpectedValueException::class);
        $this->paging->paginate($target, $this->page(), ['elasticsearch' => true]);
    }

    public function testCollectionFetchJoinHydratesEveryChildOfTheVisibleParents(): void
    {
        $em = DoctrineTestHelper::createEntityManager([CursorRecord::class]);
        $date = new \DateTimeImmutable('2026-01-01');
        foreach (\range(1, 5) as $id) {
            $parent = new CursorRecord($id, $date);
            $em->persist($parent);
            foreach (\range(1, 3) as $child) {
                $em->persist(new CursorRecord(10 * $id + $child, $date, $parent));
            }
        }
        $em->flush();
        $em->clear();
        $qb = $em->getRepository(CursorRecord::class)->createQueryBuilder('r')
            ->leftJoin('r.children', 'c')->addSelect('c')->where('r.parent IS NULL')
            ->orderBy('r.createdAt', 'DESC')->addOrderBy('r.id', 'ASC');
        $position = null;
        foreach ([[1, 2], [3, 4], [5], [3, 4], [1, 2]] as $index => $ids) {
            $page = $this->page($position, true);
            $records = $this->paging->paginate($qb, $page, ['sql_cursor' => ['composite' => true]]);
            self::assertSame($ids, \array_column($records, 'id'));
            self::assertSame(5, $page->getElementsCount());
            foreach ($records as $parent) {
                self::assertTrue($parent->children->isInitialized());
                self::assertCount(3, $parent->children);
            }
            $position = $index < 2 ? $page->getNextCursor() : $page->getPreviousCursor();
            $em->clear();
        }
        self::assertNull($position);
    }

    public function testDatesAndExistingParameterNames(): void
    {
        $em = DoctrineTestHelper::createEntityManager([CursorRecord::class]);
        foreach ([1, 2, 1, 2, 2] as $i => $day) {
            $em->persist(new CursorRecord($i + 1, new \DateTimeImmutable("2026-01-0$day 14:30:00")));
        }
        $em->flush();
        $em->clear();
        $qb = $em->getRepository(CursorRecord::class)->createQueryBuilder('r')
            ->where('r.id >= :page_key_0')->setParameter('page_key_0', 1)
            ->orderBy('r.createdAt', 'DESC')->addOrderBy('r.id', 'DESC');
        $position = null;
        foreach ([[5, 4], [2, 3], [1], [2, 3], [5, 4]] as $index => $ids) {
            $page = $this->page($position, true);
            $records = $this->paging->paginate($qb, $page, ['sql_cursor' => ['composite' => true]]);
            self::assertSame($ids, \array_column($records, 'id'));
            self::assertSame(5, $page->getElementsCount());
            $position = $index < 2 ? $page->getNextCursor() : $page->getPreviousCursor();
        }
        self::assertNull($position);
        self::assertSame(1, $qb->getParameter('page_key_0')->getValue());
        $this->expectException(InvalidArgumentException::class);
        $this->paging->paginate($qb, $this->page('["tomorrow",3]'), ['sql_cursor' => ['composite' => true]]);
    }

    public function testInvalidCompositeCursors(): void
    {
        [, $qb] = $this->sql();
        $qb->orderBy('b.title', 'ASC')->addOrderBy('b.id', 'ASC');
        $options = ['sql_cursor' => ['composite' => true]];
        foreach (['[', '{}', '[1]', '["b",null]', 'before:["x",{}]', '["a","oops"]', '["a",true]', '["a",2.5]'] as $invalid) {
            try {
                $this->paging->paginate($qb, $this->page($invalid), $options);
                self::fail('Accepted '.$invalid);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $qb->orderBy('b.id', 'ASC')->addOrderBy('b.title', 'ASC');
        $this->expectException(InvalidArgumentException::class);
        $this->paging->paginate($qb, $this->page(), $options);
    }

    public function testCannotResumeWithANewSnapshot(): void
    {
        $pit = new PointInTime(static fn () => self::fail('Unexpected open'), static fn () => self::fail('Unexpected close'));
        $target = new ElasticsearchSearch(['index' => 'books'], static fn () => self::fail('Unexpected search'), $pit);
        $this->expectException(InvalidOptionsException::class);
        $this->paging->paginate($target, $this->page('[42]'), ['elasticsearch' => ['enabled' => true, 'pit_scope' => 'test/user', 'pit' => true]]);
    }

    public function testFailedSearchClosesLatestSnapshot(): void
    {
        $closed = [];
        $pit = new PointInTime(static fn () => 'current', static function (string $id) use (&$closed) {
            $closed[] = $id;
        });
        $target = new ElasticsearchSearch(['index' => 'books'], static fn () => ['pit_id' => 'new', 'timed_out' => true, 'hits' => ['hits' => []]], $pit);
        try {
            $this->paging->paginate($target, $this->page(), ['elasticsearch' => ['enabled' => true, 'pit_scope' => 'test/user', 'pit' => true]]);
            self::fail('Partial response accepted');
        } catch (\UnexpectedValueException) {
            self::assertSame(['new'], $closed);
            self::assertNull($pit->id());
        }
    }

    public function testCallOverridesDoNotLeakIntoDefaults(): void
    {
        $paginator = new ElasticsearchPaginator(true, cursorDefaults: ['tie_breaker' => 'uid', 'backward' => true, 'pit' => true]);
        $target = new ElasticsearchSearch(['body' => ['sort' => ['rank']]], static function (array $params) {
            self::assertSame(['rank'], $params['body']['sort']);

            return ['hits' => ['hits' => [['sort' => [2]]]]];
        });
        $page = $this->page('[1]');
        $paginator->paginate($target, $page, ['elasticsearch' => ['pit' => false, 'backward' => false, 'tie_breaker' => null]]);
        self::assertNull($page->getPreviousCursor());
        $this->expectException(InvalidOptionsException::class);
        $this->expectExceptionMessage('Managed PIT');
        $paginator->paginate($target, $this->page());
    }
}
