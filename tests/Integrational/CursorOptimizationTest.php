<?php

declare(strict_types=1);

namespace Tests\Integrational;

use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CompositeOrder;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\JoinStrategy;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Elasticsearch\PointInTime;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\ExtendedCursorType;
use ChamberOrchestra\PaginationBundle\PagingInterface;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\CursorRecord;

final class CursorOptimizationTest extends KernelTestCase
{
    private PagingInterface $paging;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->paging = self::getContainer()->get('test.paging');
    }

    private function page(?string $cursor = null, bool $extended = false): mixed
    {
        return self::getContainer()->get(PaginationFactory::class)->create($extended ? ExtendedCursorType::class : CursorType::class, ['limit' => 2, 'cursor' => $cursor]);
    }

    private function records(): \Doctrine\ORM\QueryBuilder
    {
        $em = DoctrineTestHelper::createEntityManager([CursorRecord::class]);
        $db = $em->getConnection();
        if ($db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $db->executeStatement('ALTER TABLE cursorrecord ALTER COLUMN createdat TYPE timestamp(6)');
        }
        foreach ([1, 2, 2, 3, 4] as $i => $fraction) {
            $db->executeStatement('INSERT INTO CursorRecord (id, createdAt) VALUES (?, ?)', [$i + 1, '2026-01-01 00:00:00.00000'.$fraction]);
        }

        return $em->getRepository(CursorRecord::class)->createQueryBuilder('r')->orderBy('r.createdAt', 'ASC')->addOrderBy('r.id', 'ASC');
    }

    public function testFractionalSecondsAndSignedNavigation(): void
    {
        $qb = $this->records();
        foreach (['ASC', 'DESC'] as $dir) {
            $qb->orderBy('r.createdAt', $dir)->addOrderBy('r.id', $dir);
            $options = ['sql_cursor' => ['composite' => true], 'cursor_signing' => ['enabled' => true, 'secret' => \str_repeat('a', 32), 'scope' => 'tenant:1:active']];
            $parts = \array_chunk('ASC' === $dir ? \range(1, 5) : \range(5, 1), 2);
            $cursor = null;
            foreach ([0, 1, 2, 1, 0] as $step => $idx) {
                $page = $this->page($cursor);
                $rows = $this->paging->paginate($qb, $page, $options);
                self::assertSame($parts[$idx], \array_column($rows, 'id'));
                $cursor = $step < 2 ? $page->getNextCursor() : $page->getPreviousCursor();
                if ($step < 4) {
                    self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $cursor);
                }
            }
            self::assertNull($cursor);
        }
    }

    public function testBoundAndAutomaticJoinStrategy(): void
    {
        $qb = $this->records();
        CompositeOrder::apply($qb, CompositeOrder::parts($qb), '["2026-01-01 00:00:00",2]', false, static fn () => null);
        self::assertStringContainsString('r.createdAt >= :page_key_0', $qb->getDQL());
        $qb->leftJoin('r.parent', 'p')->leftJoin('p.parent', 'pp');
        self::assertFalse(JoinStrategy::requiresDistinct($qb, 'auto'));
        self::assertTrue(JoinStrategy::requiresDistinct($qb, true));
        $qb->leftJoin('pp.children', 'c');
        self::assertTrue(JoinStrategy::requiresDistinct($qb, 'auto'));
        self::assertFalse(JoinStrategy::requiresDistinct($qb, false));
        self::assertTrue(JoinStrategy::requiresDistinct($this->records()->innerJoin(CursorRecord::class, 'x', 'WITH', 'x.id <= 2'), 'auto'));
    }

    public function testPrecisionWithoutSigning(): void
    {
        $qb = $this->records();
        $options = ['sql_cursor' => ['composite' => true]];
        $page = $this->page();
        $this->paging->paginate($qb, $page, $options);
        self::assertSame('["2026-01-01 00:00:00.000002",2]', $page->getNextCursor());
        self::assertSame([3, 4], \array_column($this->paging->paginate($qb, $this->page($page->getNextCursor()), $options), 'id'));
    }

    public function testRejectCrossScopeAndTamperedTokensBeforeSearch(): void
    {
        $calls = 0;
        $search = new ElasticsearchSearch(['body' => ['sort' => ['uid']]], static function () use (&$calls) {
            ++$calls;

            return ['hits' => ['hits' => [['sort' => [1]], ['sort' => [2]], ['sort' => [3]]]]];
        });
        $page = $this->page();
        $sign = ['enabled' => true, 'scope' => 'a', 'secret' => \str_repeat('s', 32)];
        $this->paging->paginate($search, $page, ['elasticsearch' => true, 'cursor_signing' => $sign]);
        $token = $page->getNextCursor();
        foreach ([[$token, 'b'], [\substr_replace($token, '!', 2, 1), 'a'], ['[2]', 'a'], [\str_repeat('A', 17000), 'a']] as [$input,$scope]) {
            try {
                $this->paging->paginate($search, $this->page($input), ['elasticsearch' => true, 'cursor_signing' => ['scope' => $scope] + $sign]);
                self::fail('Invalid cursor accepted');
            } catch (InvalidOptionsException) {
                self::assertSame(1, $calls);
            }
        }
    }

    public function testCachedTotalAcrossRenewalAndSessionRestore(): void
    {
        $pit = new PointInTime(static fn () => 'pit1', static fn () => null);
        $calls = [];
        $fn = static function ($params) use (&$calls) {
            $calls[] = $params['body']['track_total_hits'];
            $hits = ['hits' => [['sort' => [1]], ['sort' => [2]], ['sort' => [3]]]];
            if (\end($calls)) {
                $hits['total'] = ['value' => 9, 'relation' => 'eq'];
            }

            return ['hits' => $hits, 'pit_id' => 'p'.\count($calls)];
        };
        $options = ['elasticsearch' => ['enabled' => true, 'pit' => true, 'pit_scope' => 'test/user', 'pit_cache_total' => true]];
        $position = null;
        foreach (['a', 'a'] as $term) {
            $target = new ElasticsearchSearch(['index' => 'books', 'body' => ['query' => ['term' => ['name' => $term]]]], $fn, $pit);
            $page = $this->page($position, true);
            $result = $this->paging->paginate($target, $page, $options);
            self::assertSame(9, $page->getElementsCount());
            self::assertSame(9, $result->page['hits']['total']['value']);
            $position = $page->getNextCursor();
            $pit = PointInTime::restore(static fn () => self::fail(), static fn () => null, $pit->state());
        }
        self::assertSame([true, false], $calls);
        $pit->close();
        self::assertNull($pit->cachedTotal());
    }

    public function testRawScanAndSourceSelection(): void
    {
        $pit = new PointInTime(static fn () => 'initial', static fn () => null);
        $search = new ElasticsearchSearch(['index' => 'books'], static function ($params) {
            self::assertSame([['_shard_doc' => 'asc']], $params['body']['sort']);
            self::assertFalse($params['body']['track_total_hits']);
            self::assertSame(['title'], $params['body']['_source']);

            return '{"hits":{"hits":[{"_id":"1","sort":[11]},{"_id":"2","sort":[12]},{"_id":"3","sort":[13]}]},"aggregations":{"n":5}}';
        }, $pit);
        $page = $this->page();
        $result = $this->paging->paginate($search, $page, ['elasticsearch' => ['enabled' => true, 'pit_scope' => 'test/user', 'scan' => true, 'raw_json' => true, 'source_fields' => ['title']]]);
        $source = $result->viewSource();
        if (\extension_loaded('chamger_orchestra_view')) {
            self::assertIsString($source);
            self::assertCount(2, \json_decode($source, true)['hits']['hits']);
        }
        self::assertSame(['1', '2'], \array_column(\iterator_to_array($result), '_id'));
        self::assertSame(5, $result->page['aggregations']['n']);
        self::assertSame('[12]', $page->getNextCursor());
        $pit->close();
    }

    public function testSignedSqlRejectsChangedParametersOrOrdering(): void
    {
        $qb = $this->records()->where('r.id >= :min')->setParameter('min', 1);
        $options = ['sql_cursor' => ['composite' => true], 'cursor_signing' => ['enabled' => true, 'scope' => 'tenant_1', 'secret' => \str_repeat('a', 32)]];
        $page = $this->page();
        $this->paging->paginate($qb, $page, $options);
        $token = $page->getNextCursor();
        foreach ([(clone $qb)->setParameter('min', 2), (clone $qb)->orderBy('r.createdAt', 'DESC')->addOrderBy('r.id', 'DESC')] as $changed) {
            try {
                $this->paging->paginate($changed, $this->page($token), $options);
                self::fail('Cursor was accepted for a different SQL query.');
            } catch (InvalidOptionsException $e) {
                self::assertStringContainsString('signed cursor', $e->getMessage());
            }
        }
    }

    public function testCannotRestoreCountForUnrelatedSnapshot(): void
    {
        $pit = new PointInTime(static fn () => 'a', static fn () => null, 'a');
        $pit->rememberTotal('test', 42);
        $this->expectException(InvalidOptionsException::class);
        new PointInTime(static fn () => 'b', static fn () => null, 'b', $pit->cachedTotal());
    }

    public function testSourceFilterCannotBroadenExistingRestrictions(): void
    {
        $search = new ElasticsearchSearch(['body' => ['_source' => false, 'sort' => ['uid']]], static fn () => self::fail('Unexpected search'));
        $this->expectException(InvalidOptionsException::class);
        $this->paging->paginate($search, $this->page(), ['elasticsearch' => ['enabled' => true, 'source_fields' => ['private']]]);
    }

    public function testReverseRawPageRemovesLookaheadBeforeProjection(): void
    {
        $search = new ElasticsearchSearch(['body' => ['sort' => ['uid']]], static fn () => '{"hits":{"hits":[{"_id":"4","sort":[4]},{"_id":"3","sort":[3]},{"_id":"2","sort":[2]}]}}');
        $page = $this->page('before:[5]');
        $result = $this->paging->paginate($search, $page, ['elasticsearch' => ['enabled' => true, 'raw_json' => true, 'backward' => true]]);
        $data = $result->viewSource();
        if (\is_string($data)) {
            $data = \json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        }
        self::assertSame(['3', '4'], \array_column($data['hits']['hits'], '_id'));
        self::assertSame('before:[3]', $page->getPreviousCursor());
        self::assertSame('[4]', $page->getNextCursor());
    }

    public function testRawFailureClosesLatestSnapshot(): void
    {
        $closed = null;
        $pit = new PointInTime(static fn () => 'old', static function ($id) use (&$closed) { $closed = $id; });
        $search = new ElasticsearchSearch(['index' => 'items'], static fn () => '{"pit_id":"new","terminated_early":true,"hits":{"hits":[]}}', $pit);
        try {
            $this->paging->paginate($search, $this->page(), ['elasticsearch' => ['enabled' => true, 'raw_json' => true, 'pit_scope' => 'test/user', 'scan' => true]]);
            self::fail('Partial page accepted');
        } catch (\UnexpectedValueException) {
            self::assertSame('new', $closed);
        }
    }

    public function testSigningRequiresScopeAndRejectsExpiredLinks(): void
    {
        $options = ['enabled' => true, 'secret' => \str_repeat('a', 32), 'ttl' => 1];
        $context = static fn () => 'test';
        try {
            \ChamberOrchestra\PaginationBundle\Cursor\CursorToken::forCall([], $options, $context);
            self::fail('Missing scope accepted');
        } catch (InvalidOptionsException $e) {
            self::assertStringContainsString('scope', $e->getMessage());
        }
        $codec = \ChamberOrchestra\PaginationBundle\Cursor\CursorToken::forCall([], $options + ['scope' => 'test'], $context);
        $now = \time();
        $token = $codec->encode('123');
        self::assertSame('123', $codec->decode($token, $now));
        $this->expectException(InvalidOptionsException::class);
        $codec->decode($token, \time() + 2);
    }
}
