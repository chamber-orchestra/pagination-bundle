<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('chamber_orchestra_pagination');
        $children = $tree->getRootNode()->children();
        $cache = $children->arrayNode('count_cache')->addDefaultsIfNotSet()->children();
        $cache->booleanNode('enabled')->defaultFalse();
        $cache->integerNode('ttl')->min(1)->defaultValue(60);
        $sql = $children->arrayNode('sql_cursor')->addDefaultsIfNotSet()->children();
        $sql->booleanNode('composite')->defaultFalse();
        $sql->enumNode('distinct_joins')->values([true, false, 'auto'])->defaultValue('auto');
        $sql->booleanNode('bound')->defaultTrue();
        $sql->enumNode('collection_strategy')->values(['auto', 'parents_first', 'doctrine'])->defaultValue('auto');
        $sql->booleanNode('infer_total')->defaultTrue();
        $sql->integerNode('timeout_ms')->min(0)->max(2147483647)->defaultValue(0);
        $dbal = $children->arrayNode('dbal')->addDefaultsIfNotSet()->children();
        $dbal->booleanNode('enabled')->defaultFalse();
        $dbal->enumNode('count_mode')->values(['separate', 'window'])->defaultValue('separate');
        $dbal->booleanNode('infer_total')->defaultTrue();
        $dbal->integerNode('timeout_ms')->min(0)->max(2147483647)->defaultValue(0);
        $signing = $children->arrayNode('cursor_signing')->addDefaultsIfNotSet()->children();
        $signing->booleanNode('enabled')->defaultFalse();
        $signing->scalarNode('secret')->defaultNull();
        $signing->integerNode('ttl')->min(1)->max(31536000)->defaultValue(900);
        $signing->integerNode('max_bytes')->min(64)->max(65536)->defaultValue(16384);
        $search = $children->arrayNode('elasticsearch')->addDefaultsIfNotSet()->children();
        $search->booleanNode('enabled')->defaultFalse();
        $search->integerNode('max_result_window')->min(1)->defaultValue(10000);
        $search->booleanNode('track_total_hits')->defaultNull();

        $search->booleanNode('backward')->defaultFalse();
        $search->scalarNode('tie_breaker')->defaultNull();
        $search->booleanNode('pit')->defaultFalse();
        $search->scalarNode('pit_keep_alive')->defaultValue('1m');

        $search->booleanNode('pit_cache_total')->defaultFalse();
        $search->booleanNode('scan')->defaultFalse();
        $search->booleanNode('raw_json')->defaultFalse();
        $search->arrayNode('source_fields')->scalarPrototype()->end()->defaultValue([]);

        $search->booleanNode('single_pass')->defaultTrue();
        $search->integerNode('timeout_ms')->min(0)->max(2147483647)->defaultValue(0);
        $search->integerNode('max_concurrent_shard_requests')->min(0)->max(2147483647)->defaultValue(0);

        return $tree;
    }
}
