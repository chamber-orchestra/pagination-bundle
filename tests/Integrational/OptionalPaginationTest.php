<?php

declare(strict_types=1);

namespace Tests\Integrational;

use ChamberOrchestra\PaginationBundle\CountCache;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Exception\PageOutOfRangeException;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\ExtendedCursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\PaginationType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;
use ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\PaginatorRegistry;
use ChamberOrchestra\PaginationBundle\Paginator\QueryPaginator;
use ChamberOrchestra\PaginationBundle\Paging;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class OptionalPaginationTest extends KernelTestCase
{
    private PaginationFactory $factory;
    private \ChamberOrchestra\PaginationBundle\PagingInterface $paging;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->factory = self::getContainer()->get(PaginationFactory::class);
        $this->paging = self::getContainer()->get('test.paging');
    }

    public function testCountCacheIsScopedAndCallOptionsAreTemporary(): void
    {
        $paginator = $this->createMock(QueryPaginator::class);
        $paginator->method('supports')->willReturn(true);
        $paginator->expects(self::exactly(7))->method('paginate')->willReturn([]);
        $paginator->expects(self::exactly(5))->method('count')->willReturn(0, 2, 3, 4, 5);
        $paging = new Paging(new PaginatorRegistry([$paginator]), new CountCache(new ArrayAdapter(), true, 60));
        $page = $this->factory->create(RangeType::class, ['page' => 1]);
        $target = new \stdClass();
        foreach ([
            [['key' => 'tenant:1:active'], 0],
            [['key' => 'tenant:1:active'], 0],
            [['key' => 'tenant:2:active'], 2],
            [false, 3],
            [['key' => 'tenant:1:active'], 0],
            [['key' => 'tenant:1:active', 'ttl' => 2], 4],
            [[], 5],
        ] as [$options,$expected]) {
            $paging->paginate($target, $page, ['count_cache' => $options]);
            self::assertSame($expected, $page->getElementsCount());
        }
    }

    public function testCacheOptInForOneCallOnly(): void
    {
        $cache = new CountCache(new ArrayAdapter());
        $calls = 0;
        $count = static function () use (&$calls): int { return ++$calls; };
        $on = ['enabled' => true, 'key' => 'products:admin:active'];
        self::assertSame(1, $cache->resolve($on, $count));
        self::assertSame(1, $cache->resolve($on, $count));
        self::assertSame(2, $cache->resolve(['key' => $on['key']], $count));
        $this->expectException(InvalidOptionsException::class);
        $cache->resolve(['ttl' => 0] + $on, $count);
    }

    public function testCacheUsesRequestedExpiryAndDoesNotStoreExceptions(): void
    {
        $pool = new ArrayAdapter();
        $cache = new CountCache($pool, true, 60);
        $options = ['key' => 'book-count', 'ttl' => 17];
        try {
            $cache->resolve($options, static fn () => throw new \RuntimeException('Database unavailable'));
            self::fail('Expected count failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('Database unavailable', $e->getMessage());
        }
        // A miss may leave an internal placeholder. The next call must retry the loader.
        $start = \microtime(true);
        self::assertSame(9, $cache->resolve($options, static fn () => 9));
        $key = \array_key_first($pool->getValues());
        $expiry = $pool->getItem($key)->getMetadata()['expiry'];
        self::assertGreaterThanOrEqual($start + 16, $expiry);
        self::assertLessThanOrEqual(\microtime(true) + 18, $expiry);
    }

    public function testPitPreservesImplicitShardDocAndUpdatedPitId(): void
    {
        $page = $this->factory->create(CursorType::class, ['limit' => 1, 'cursor' => '[5,21]']);
        $target = new ElasticsearchSearch(['body' => ['sort' => ['rank'], 'pit' => ['id' => 'original']]], static function (array $params): array {
            self::assertSame([5, 21], $params['body']['search_after']);

            return ['pit_id' => 'next', 'hits' => ['hits' => [['sort' => [5, 23]], ['sort' => [7, 25]]]]];
        });
        $rows = $this->paging->paginate($target, $page, ['elasticsearch' => true]);
        self::assertSame('next', $rows->page['pit_id']);
        self::assertSame('[5,23]', $page->getNextCursor());
    }

    public function testSearchRequiresOptInAndExtendedPageUsesOneResponse(): void
    {
        $calls = 0;
        $search = new ElasticsearchSearch(['index' => 'products', 'body' => ['query' => ['term' => ['tenant' => 3]]]], static function (array $params) use (&$calls): array {
            ++$calls;
            self::assertSame(3, $params['body']['query']['term']['tenant']);
            self::assertTrue($params['body']['track_total_hits']);
            self::assertSame(2, $params['body']['from']);
            self::assertSame(2, $params['body']['size']);

            return ['aggregations' => ['brands' => []], 'hits' => ['total' => ['value' => 3, 'relation' => 'eq'], 'hits' => [['_id' => '3']]]];
        });
        $page = $this->factory->create(RangeType::class, ['page' => 2, 'limit' => 2]);
        $result = $this->paging->paginate($search, $page, ['elasticsearch' => true]);
        self::assertSame([['_id' => '3']], \iterator_to_array($result));
        self::assertSame(['brands' => []], $result->page['aggregations']);
        self::assertSame(3, $page->getElementsCount());
        self::assertSame(1, $calls);
        $this->expectException(InvalidOptionsException::class);
        $this->paging->paginate($search, $page);
    }

    public function testCursorUsesLastVisibleTupleAndDropsOnlyLookahead(): void
    {
        $calls = [];
        $target = new ElasticsearchSearch(['body' => ['sort' => [['rank' => 'desc'], ['key' => 'asc']]]], static function (array $request) use (&$calls): array {
            $calls[] = $request['body'];
            $hits = [['sort' => [1.0, 'a']], ['sort' => [1.0, 'b']], ['sort' => [0.75, 'c']]];

            return ['hits' => ['hits' => isset($request['body']['search_after']) ? [$hits[2]] : $hits]];
        });
        $paging = new Paging(new PaginatorRegistry([new ElasticsearchPaginator(true)]));
        $first = $this->factory->create(CursorType::class, ['limit' => 2]);
        $items = $paging->paginate($target, $first);
        self::assertCount(2, \iterator_to_array($items));
        self::assertCount(2, $items->page['hits']['hits']);
        self::assertFalse($calls[0]['track_total_hits']);
        self::assertSame(3, $calls[0]['size']);
        self::assertArrayNotHasKey('from', $calls[0]);
        $second = $this->factory->create(CursorType::class, ['limit' => 2, 'cursor' => $first->getNextCursor()]);
        $paging->paginate($target, $second, ['elasticsearch' => ['track_total_hits' => true]]);
        self::assertTrue($calls[1]['track_total_hits']);
        self::assertSame([1.0, 'b'], $calls[1]['search_after']);
        self::assertNull($second->getNextCursor());
        self::assertCount(2, $calls);
        $this->expectException(InvalidOptionsException::class);
        $paging->paginate($target, $first, ['elasticsearch' => false]);
    }

    public function testExtendedCursorAndExactZero(): void
    {
        $target = new ElasticsearchSearch(['body' => ['sort' => ['id']]], static fn () => ['hits' => ['total' => ['value' => 0, 'relation' => 'eq'], 'hits' => []]]);
        $page = $this->factory->create(ExtendedCursorType::class, ['limit' => 20]);
        $this->paging->paginate($target, $page, ['elasticsearch' => true]);
        self::assertSame(0, $page->getElementsCount());
        self::assertNull($page->getNextCursor());
    }

    public function testSymfonyCacheIsUsedForDoctrineAndRowsStayFresh(): void
    {
        $em = \Tests\Fixtures\Doctrine\DoctrineTestHelper::createEntityManager();
        $repo = $em->getRepository(\Tests\Fixtures\Entity\Book::class);
        $page = $this->factory->create(RangeType::class, ['page' => 1, 'limit' => 20]);
        $options = ['count_cache' => ['enabled' => true, 'key' => 'books.'.\bin2hex(\random_bytes(8))]];
        $this->paging->paginate($repo, $page, $options);
        self::assertSame(0, $page->getElementsCount());
        \Tests\Fixtures\Doctrine\DoctrineTestHelper::seedBooks($em, ['New']);
        $items = $this->paging->paginate($repo, $page, $options);
        self::assertCount(1, $items);
        self::assertSame(0, $page->getElementsCount());
        $this->paging->paginate($repo, $page, ['count_cache' => false]);
        self::assertSame(1, $page->getElementsCount());
        $builder = $repo->createQueryBuilder('book');
        $this->paging->paginate($builder, $page, $options);
        self::assertSame(1, $page->getElementsCount());
    }

    public function testInvalidSearchRequestOptionsFailBeforeCallingClient(): void
    {
        $target = new ElasticsearchSearch([], static fn () => self::fail('Unexpected search'));
        $extended = $this->factory->create(RangeType::class, ['page' => 1]);
        foreach ([['enabled' => true, 'track_total_hits' => false], ['enabled' => true, 'max_result_window' => 0], ['enabled' => true, 'unknown' => true]] as $options) {
            try {
                $this->paging->paginate($target, $extended, ['elasticsearch' => $options]);
                self::fail('Invalid settings');
            } catch (InvalidOptionsException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testConfiguredWindowAndTotalsAreOverriddenOnlyForThisCall(): void
    {
        $paginator = new ElasticsearchPaginator(true, 10, true);
        $page = $this->factory->create(PaginationType::class, ['page' => 2, 'limit' => 10]);
        $search = new ElasticsearchSearch(['size' => 3, 'from' => 99, 'track_total_hits' => true, 'body' => ['search_after' => [1]]], static function (array $params): array {
            self::assertSame(['body' => ['size' => 10, 'track_total_hits' => false, 'from' => 10]], $params);

            return ['hits' => ['hits' => []]];
        });
        $paginator->paginate($search, $page, ['elasticsearch' => ['max_result_window' => 20, 'track_total_hits' => false]]);
        $this->expectException(PageOutOfRangeException::class);
        $paginator->paginate($search, $page);
    }

    public static function incompletePages(): iterable
    {
        foreach ([['timed_out' => true], ['_shards' => ['failed' => 1]], ['error' => []], ['terminated_early' => true], ['hits' => ['hits' => [], 'total' => ['value' => 10000, 'relation' => 'gte']]], ['hits' => ['hits' => []]], ['hits' => ['hits' => [1], 'total' => 1]]] as $partial) {
            yield [$partial + ['hits' => ['hits' => [], 'total' => 0]]];
        }
    }

    #[DataProvider('incompletePages')]
    public function testIncompletePagesCannotSupplyExactTotals(array $response): void
    {
        $target = new ElasticsearchSearch([], static fn () => $response);
        $this->expectException(\UnexpectedValueException::class);
        $this->paging->paginate($target, $this->factory->create(RangeType::class, ['page' => 1]), ['elasticsearch' => true]);
    }

    public function testWindowAndCursorValidationPrecedeSearch(): void
    {
        $target = new ElasticsearchSearch(['body' => ['sort' => ['id']]], static fn () => self::fail('Unexpected search'));
        foreach (['bad', '{}', '[]', '[{}]', '[1e999]', '[1,2]'] as $cursor) {
            try {
                $this->paging->paginate($target, $this->factory->create(CursorType::class, ['cursor' => $cursor]), ['elasticsearch' => true]);
                self::fail('Bad cursor');
            } catch (InvalidOptionsException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(PageOutOfRangeException::class);
        $this->paging->paginate($target, $this->factory->create(PaginationType::class, ['page' => 2, 'limit' => 50]), ['elasticsearch' => ['enabled' => true, 'max_result_window' => 99]]);
    }
}
