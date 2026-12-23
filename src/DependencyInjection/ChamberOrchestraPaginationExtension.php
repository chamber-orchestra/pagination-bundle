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
use ChamberOrchestra\PaginationBundle\Pagination\Type\PaginationTypeInterface;
use ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator;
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
        $search = $config['elasticsearch'];
        if (!\is_array($cache) || !\is_array($search)) {
            throw new \LogicException('Invalid pagination configuration.');
        }
        $container->getDefinition(CountCache::class)
            ->setArgument('$pool', new Reference('cache.app'))
            ->setArgument('$enabled', $cache['enabled'])
            ->setArgument('$ttl', $cache['ttl']);
        $container->getDefinition(ElasticsearchPaginator::class)
            ->setArgument('$enabled', $search['enabled'])
            ->setArgument('$maxResultWindow', $search['max_result_window'])
            ->setArgument('$trackTotalHits', $search['track_total_hits']);

        $container
            ->registerForAutoconfiguration(PaginationTypeInterface::class)
            ->addTag('pagination.type');
    }
}
