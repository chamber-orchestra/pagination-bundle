<?php

declare(strict_types=1);

namespace Tests\Unit\DependencyInjection;

use ChamberOrchestra\PaginationBundle\DependencyInjection\ChamberOrchestraPaginationExtension;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationRegistry;
use ChamberOrchestra\PaginationBundle\Paginator\PaginatorRegistry;
use ChamberOrchestra\PaginationBundle\Paging;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ChamberOrchestraPaginationExtensionTest extends TestCase
{
    public function testLoadsServiceDefinitions(): void
    {
        $container = new ContainerBuilder();
        $extension = new ChamberOrchestraPaginationExtension();

        $extension->load([], $container);

        $this->assertTrue($container->hasDefinition(Paging::class));
        $this->assertTrue($container->hasDefinition(PaginationFactory::class));
        $this->assertTrue($container->hasDefinition(PaginatorRegistry::class));
        $this->assertTrue($container->hasDefinition(PaginationRegistry::class));
    }

    public function testFeatureConfigurationMergesWithoutEnablingOtherFeatures(): void
    {
        $extension = new ChamberOrchestraPaginationExtension();
        $container = new ContainerBuilder();
        $extension->load([['count_cache' => ['ttl' => 45]], ['count_cache' => ['enabled' => true], 'elasticsearch' => ['max_result_window' => 200, 'track_total_hits' => false]]], $container);
        $cache = $container->getDefinition(\ChamberOrchestra\PaginationBundle\CountCache::class);
        $elastic = $container->getDefinition(\ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator::class);
        self::assertTrue($cache->getArgument('$enabled'));
        self::assertSame(45, $cache->getArgument('$ttl'));
        self::assertFalse($elastic->getArgument('$enabled'));
        self::assertSame(200, $elastic->getArgument('$maxResultWindow'));
        self::assertFalse($elastic->getArgument('$trackTotalHits'));
    }

    public function testInvalidGlobalTtlIsRejected(): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        (new ChamberOrchestraPaginationExtension())->load([['count_cache' => ['ttl' => 0]]], new ContainerBuilder());
    }

    public function testCursorDefaultsReachBothDoctrineServicesAndSearch(): void
    {
        $container = new ContainerBuilder();
        $defaults = ['backward' => true, 'tie_breaker' => 'uid', 'pit' => true, 'pit_keep_alive' => '3m'];
        (new ChamberOrchestraPaginationExtension())->load([[
            'sql_cursor' => ['composite' => true, 'distinct_joins' => false],
            'elasticsearch' => $defaults + ['enabled' => true],
        ]], $container);
        $sql = $container->getDefinition(\ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator::class);
        $decorator = $container->getDefinition(\ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CursorFieldPaging::class);
        $search = $container->getDefinition(\ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator::class);
        self::assertTrue($sql->getArgument('$composite'));
        self::assertFalse($sql->getArgument('$distinctJoins'));
        self::assertTrue($decorator->getArgument('$composite'));
        self::assertSame($defaults + ['pit_cache_total' => false, 'scan' => false, 'raw_json' => false, 'source_fields' => [], 'single_pass' => true, 'timeout_ms' => 0, 'max_concurrent_shard_requests' => 0], $search->getArgument('$cursorDefaults'));
    }

    public function testOptimizationConfiguration(): void
    {
        $container = new ContainerBuilder();
        $sign = ['enabled' => true, 'secret' => \str_repeat('x', 32), 'ttl' => 100, 'max_bytes' => 256];
        (new ChamberOrchestraPaginationExtension())->load([[
            'cursor_signing' => $sign,
            'sql_cursor' => ['distinct_joins' => 'auto', 'bound' => false, 'collection_strategy' => 'parents_first', 'timeout_ms' => 100, 'infer_total' => false],
            'dbal' => ['enabled' => true, 'count_mode' => 'window'],
            'elasticsearch' => ['scan' => true, 'source_fields' => ['uid'], 'raw_json' => true, 'pit_cache_total' => true],
        ]], $container);
        $sql = $container->getDefinition(\ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator::class);
        $es = $container->getDefinition(\ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator::class);
        self::assertSame('auto', $sql->getArgument('$distinctJoins'));
        self::assertFalse($sql->getArgument('$bound'));
        self::assertSame('parents_first', $sql->getArgument('$collectionStrategy'));
        self::assertFalse($sql->getArgument('$inferTotal'));
        self::assertSame(100, $container->getDefinition(Paging::class)->getArgument('$timeoutMs'));
        self::assertSame('window', $container->getDefinition(\ChamberOrchestra\PaginationBundle\Paginator\DbalPaginator::class)->getArgument('$countMode'));
        self::assertSame($sign, $sql->getArgument('$signing'));
        self::assertSame($sign, $es->getArgument('$signing'));
        $defaults = $es->getArgument('$cursorDefaults');
        self::assertTrue($defaults['scan']);
        self::assertTrue($defaults['raw_json']);
        self::assertTrue($defaults['pit_cache_total']);
        self::assertSame(['uid'], $defaults['source_fields']);
    }
}
