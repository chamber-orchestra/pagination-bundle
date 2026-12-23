<?php

declare(strict_types=1);

namespace Tests\Integrational;

use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\SqlTimeout;
use ChamberOrchestra\PaginationBundle\Doctrine\DbalSelect;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Elasticsearch\PointInTime;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\ExtendedCursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;
use ChamberOrchestra\PaginationBundle\PagingInterface;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;

final class PagingGuardTest extends KernelTestCase
{
    private PagingInterface $paging;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->paging = self::getContainer()->get('test.paging');
    }

    private function cursor(?string $cursor = null, bool $extended = false): mixed
    {
        return self::getContainer()->get(PaginationFactory::class)->create($extended ? ExtendedCursorType::class : CursorType::class, ['limit' => 2, 'cursor' => $cursor]);
    }

    public function testTimeoutDoesNotLeakIntoCallerTransaction(): void
    {
        $db = DoctrineTestHelper::createEntityManager()->getConnection();
        if (!$db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->expectException(InvalidOptionsException::class);
            SqlTimeout::run($db, 100, static fn () => null);

            return;
        }
        $db->beginTransaction();
        try {
            $db->executeStatement("SET LOCAL statement_timeout = '2s'");
            self::assertSame('50ms', SqlTimeout::run($db, 50, static fn () => $db->fetchOne('SHOW statement_timeout')));
            self::assertSame('2s', $db->fetchOne('SHOW statement_timeout'));
            try {
                SqlTimeout::run($db, 10, static fn () => $db->fetchOne('SELECT pg_sleep(0.1)'));
                self::fail('Expected cancellation');
            } catch (\Doctrine\DBAL\Exception $e) {
                self::assertStringContainsString('statement timeout', $e->getMessage());
            }
            self::assertSame('2s', $db->fetchOne('SHOW statement_timeout'));
            self::assertSame(1, $db->getTransactionNestingLevel());
        } finally {
            $db->rollBack();
        }
    }

    public function testDbalBothDirectionsAndWindowTotal(): void
    {
        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['b', 'a', 'b', 'c', 'b', 'x']);
        $db = $em->getConnection();
        $qb = $db->createQueryBuilder()->select('id', 'title')->from('Book')->where('title <> :ignored')->setParameter('ignored', 'x');
        $base = $qb->getSQL();
        $target = new DbalSelect($db, $qb, ['title' => 'DESC', 'id' => 'ASC']);
        $options = ['dbal' => ['enabled' => true], 'cursor_signing' => ['enabled' => true, 'scope' => 'user1', 'secret' => \str_repeat('x', 32)]];
        $cursor = null;
        foreach ([[4, 1], [3, 5], [2], [3, 5], [4, 1]] as $i => $ids) {
            $page = $this->cursor($cursor, true);
            $rows = $this->paging->paginate($target, $page, $options);
            self::assertSame($ids, \array_column($rows, 'id'));
            self::assertSame(5, $page->getElementsCount());
            $cursor = $i < 2 ? $page->getNextCursor() : $page->getPreviousCursor();
        }
        self::assertNull($cursor);
        foreach (['separate', 'window'] as $mode) {
            foreach ([1 => [4, 1], 2 => [3, 5], 3 => [2], 4 => []] as $number => $ids) {
                $page = self::getContainer()->get(PaginationFactory::class)->create(RangeType::class, ['page' => $number, 'limit' => 2]);
                $rows = $this->paging->paginate($target, $page, ['dbal' => ['enabled' => true, 'count_mode' => $mode]]);
                self::assertSame($ids, \array_column($rows, 'id'));
                self::assertSame(5, $page->getElementsCount());
                if ($rows) {
                    self::assertSame(['id', 'title'], \array_keys($rows[0]));
                }
            }
        }
        self::assertSame($base, $qb->getSQL());
        $this->expectException(InvalidOptionsException::class);
        $this->paging->paginate($target, $this->cursor());
    }

    public function testRawUnsignedLong(): void
    {
        $body = '{"hits":{"hits":[{"_id":"a","sort":[10000000000000000001]},{"_id":"b","sort":[10000000000000000002]},{"_id":"c","sort":[10000000000000000003]}]}}';
        $target = new ElasticsearchSearch(['body' => ['sort' => ['uid']]], static fn () => $body);
        $page = $this->cursor();
        $rows = $this->paging->paginate($target, $page, ['elasticsearch' => ['enabled' => true, 'raw_json' => true]]);
        self::assertSame('["10000000000000000002"]', $page->getNextCursor());
        self::assertSame('10000000000000000002', $rows->page['hits']['hits'][1]['sort'][0]);
    }

    public function testPitScopeMustSurviveRestoreAndIdRotation(): void
    {
        $count = 0;
        $open = static fn () => 'first';
        $close = static fn () => null;
        $pit = new PointInTime($open, $close);
        $options = ['elasticsearch' => ['enabled' => true, 'pit' => true, 'pit_scope' => 'tenant-1/nav1', 'timeout_ms' => 500, 'max_concurrent_shard_requests' => 2]];
        $params = ['index' => 'books', 'routing' => 'a', 'body' => ['query' => ['term' => ['v' => 1]]]];
        $read = static function ($request) use (&$count) {
            ++$count;
            self::assertSame('500ms', $request['body']['timeout']);
            self::assertSame(2, $request['max_concurrent_shard_requests']);

            return ['pit_id' => 'rotated', 'hits' => ['hits' => [['sort' => [1]], ['sort' => [2]], ['sort' => [3]]]]];
        };
        $this->paging->paginate(new ElasticsearchSearch($params, $read, $pit), $this->cursor(), $options);
        $restored = PointInTime::restore($open, $close, $pit->state());
        foreach ([['index' => 'wrong'], ['routing' => 'b'], ['body' => ['query' => ['term' => ['v' => 2]]]], []] as $change) {
            $settings = $options;
            if ([] === $change) {
                $settings['elasticsearch']['pit_scope'] = 'tenant-2/nav1';
            }
            try {
                $this->paging->paginate(new ElasticsearchSearch($change + $params, $read, $restored), $this->cursor(), $settings);
                self::fail('Mixed PIT scope');
            } catch (InvalidOptionsException) {
                self::assertSame(1, $count);
            }
        }
        $this->paging->paginate(new ElasticsearchSearch($params, $read, $restored), $this->cursor('[2]'), $options);
        self::assertSame(2, $count);
        $restored->close();
        self::assertNull($restored->state());
    }

    public function testNativeProjectionAndPaginationShareBoundary(): void
    {
        $target = new ElasticsearchSearch(['body' => ['sort' => ['uid']]], static fn () => '{"hits":{"hits":[{"_id":"a","sort":[1]},{"_id":"b","sort":[2]},{"_id":"c","sort":[3]}]}}', projection: [['id' => 'string'], ['id' => ['_id']]]);
        foreach ([false, true] as $reverse) {
            $page = $this->cursor($reverse ? 'before:[4]' : null);
            $rows = $this->paging->paginate($target, $page, ['elasticsearch' => ['enabled' => true, 'raw_json' => true, 'backward' => true]]);
            self::assertSame($reverse ? '[1]' : '[2]', $page->getNextCursor());
            $ids = $reverse ? ['b', 'a'] : ['a', 'b'];
            if (\function_exists('chamger_orchestra_view_try_elasticsearch_page')) {
                self::assertSame($ids, \array_column(\json_decode($rows->projectedJson, true)['data'], 'id'));
            } else {
                self::assertNull($rows->projectedJson);
            }
            self::assertSame($ids, \array_column($rows->page['hits']['hits'], '_id'));
        }
    }
}
