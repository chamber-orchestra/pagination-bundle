<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle;

use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\SqlTimeout;
use ChamberOrchestra\PaginationBundle\Exception\LogicException;
use ChamberOrchestra\PaginationBundle\Exception\RuntimeException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Paginator\DbalPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\ElasticsearchPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\EntityRepositoryPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\PaginatorRegistry;
use ChamberOrchestra\PaginationBundle\Paginator\QueryPaginator;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

readonly class Paging implements PagingInterface
{
    public function __construct(
        private PaginatorRegistry $registry,
        private ?CountCache $countCache = null,
        private bool $inferTotal = true,
        private int $timeoutMs = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return iterable<mixed>
     */
    public function paginate(mixed $target, PaginationInterface $pagination, array $options = []): iterable
    {
        if ($pagination->getLimit() < 1) {
            throw new LogicException('Invalid per page limit, it must be a positive number');
        }

        if ($target instanceof Query || $target instanceof QueryBuilder || $target instanceof EntityRepository) {
            $settings = $options['sql_cursor'] ?? [];
            if (!\is_array($settings)) {
                throw new Exception\InvalidArgumentException('Expected SQL pagination settings.');
            }
            $timeout = $settings['timeout_ms'] ?? $this->timeoutMs;
            if (0 !== $timeout) {
                $em = ($target instanceof EntityRepository ? $target->createQueryBuilder('pagination_root') : $target)->getEntityManager();

                return SqlTimeout::run($em->getConnection(), $timeout, function () use ($target, $pagination, $options): iterable {
                    $rows = $this->paginateInternal($target, $pagination, $options);

                    // A repository Criteria result may be lazy. Execute it inside the guarded scope.
                    return $target instanceof EntityRepository && !\is_array($rows) ? \iterator_to_array($rows) : $rows;
                });
            }
        }

        return $this->paginateInternal($target, $pagination, $options);
    }

    /**
     * @param array<string,mixed> $options
     *
     * @return iterable<mixed>
     */
    private function paginateInternal(mixed $target, PaginationInterface $pagination, array $options): iterable
    {
        $paginator = $this->registry->getSupportedPaginator($target, $pagination);
        if (null === $paginator) {
            throw new RuntimeException(\sprintf('No supported paginator for target "%s".', \get_debug_type($target)));
        }

        if ($pagination instanceof ExtendedPaginationInterface && !$pagination instanceof CursorPaginationInterface && !$paginator instanceof ElasticsearchPaginator && !$paginator instanceof DbalPaginator) {
            $settings = $options['sql_cursor'] ?? [];
            if (($paginator instanceof QueryPaginator || $paginator instanceof EntityRepositoryPaginator)
                && 1 === $pagination->getPosition() && false === ($options['count_cache'] ?? false)
                && \is_array($settings) && true === ($settings['infer_total'] ?? $this->inferTotal)
                && (($paginator instanceof QueryPaginator && ($target instanceof QueryBuilder || $target instanceof Query) && $paginator->canInferFirstPageTotal($target, $options))
                    || ($paginator instanceof EntityRepositoryPaginator && \is_array($options['criteria'] ?? [])))) {
                $rows = $paginator->paginate($target, $pagination, $options);
                if (!\is_countable($rows)) {
                    $rows = \iterator_to_array($rows);
                }
                $size = \count($rows);
                $pagination->setElementsCount($size < $pagination->getLimit() ? $size : $paginator->count($target, $options));

                return $rows;
            }
            if (isset($options['count_cache']) && null !== $this->countCache && ($paginator instanceof QueryPaginator || $paginator instanceof EntityRepositoryPaginator)) {
                $total = $this->countCache->resolve($options['count_cache'], static fn (): int => $paginator->count($target, $options), $paginator::class);
            } else {
                $total = $paginator->count($target, $options);
            }
            $pagination->setElementsCount($total);
        }

        return $paginator->paginate($target, $pagination, $options);
    }
}
