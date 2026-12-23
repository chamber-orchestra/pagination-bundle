<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\DependencyInjection;

use ChamberOrchestra\PaginationBundle\CountCache;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CursorFieldPaging;
use ChamberOrchestra\PaginationBundle\Pagination\Type\PaginationTypeInterface;
use ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\DbalPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\QueryPaginator;
use ChamberOrchestra\PaginationBundle\Paging;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

final class ChamberOrchestraPaginationExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.php');

        $config = $this->processConfiguration(new Configuration(), $configs);
        $cache = $config['count_cache'];
        $sql = $config['sql_cursor'];
        $search = $config['elasticsearch'];
        $dbal = $config['dbal'];
        if (!\is_array($dbal) || !\is_array($sql) || !\is_array($cache) || !\is_array($search)) {
            throw new \LogicException('Invalid pagination configuration.');
        }
        $container->getDefinition(Paging::class)
            ->setArgument('$inferTotal', $sql['infer_total'])
            ->setArgument('$timeoutMs', $sql['timeout_ms']);
        $container->getDefinition(DbalPaginator::class)
            ->setArgument('$enabled', $dbal['enabled'])
            ->setArgument('$countMode', $dbal['count_mode'])
            ->setArgument('$timeoutMs', $dbal['timeout_ms'])
            ->setArgument('$inferTotal', $dbal['infer_total'])
            ->setArgument('$signing', $config['cursor_signing']);
        if ($container->hasDefinition(CursorQueryPaginator::class)) {
            $container->getDefinition(QueryPaginator::class)
                ->setArgument('$distinctJoins', $sql['distinct_joins'])
                ->setArgument('$collectionStrategy', $sql['collection_strategy']);
            $container->getDefinition(CursorQueryPaginator::class)
                ->setArgument('$composite', $sql['composite'])
                ->setArgument('$distinctJoins', $sql['distinct_joins'])
                ->setArgument('$bound', $sql['bound'])
                ->setArgument('$collectionStrategy', $sql['collection_strategy'])
                ->setArgument('$inferTotal', $sql['infer_total'])
                ->setArgument('$signing', $config['cursor_signing']);
            $container->getDefinition(CursorFieldPaging::class)
                ->setArgument('$composite', $sql['composite']);
        }
        $container->getDefinition(CountCache::class)
            ->setArgument('$pool', new Reference('cache.app'))
            ->setArgument('$enabled', $cache['enabled'])
            ->setArgument('$ttl', $cache['ttl']);
        $container->getDefinition(ElasticsearchPaginator::class)
            ->setArgument('$enabled', $search['enabled'])
            ->setArgument('$maxResultWindow', $search['max_result_window'])
            ->setArgument('$trackTotalHits', $search['track_total_hits'])
            ->setArgument('$signing', $config['cursor_signing'])
            ->setArgument('$cursorDefaults', \array_intersect_key($search, \array_flip(['backward', 'tie_breaker', 'pit', 'pit_keep_alive', 'pit_cache_total', 'scan', 'raw_json', 'source_fields', 'single_pass', 'timeout_ms', 'max_concurrent_shard_requests'])));

        $container
            ->registerForAutoconfiguration(PaginationTypeInterface::class)
            ->addTag('pagination.type');
    }
}
