<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\Paginator;

use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CollectionPage;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\JoinStrategy;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\SqlOptions;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationUtil;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

class QueryPaginator extends AbstractPaginator
{
    public const string HINT_FETCH_JOIN_COLLECTION = 'pagination.fetch_join_collection';

    public function __construct(
        private readonly bool|string $distinctJoins = 'auto',
        private readonly string $collectionStrategy = 'auto',
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return iterable<mixed>
     *
     * @throws \Exception
     */
    public function paginate(mixed $target, PaginationInterface $pagination, array $options = []): iterable
    {
        // clone: never leak limit/offset into the caller's Query
        $query = $target instanceof QueryBuilder ? $target->getQuery() : $target;
        \assert($query instanceof Query);
        if ($target === $query) {
            // Doctrine resets bindings and hints in AbstractQuery::__clone().
            $query = clone $target;
            $query->setParameters(clone $target->getParameters());
            foreach ($target->getHints() as $name => $value) {
                $query->setHint($name, $value);
            }
        }

        $query
            ->setFirstResult(PaginationUtil::getOffset($pagination))
            ->setMaxResults($pagination->getLimit());

        $settings = SqlOptions::resolve($options['sql_cursor'] ?? [], $this->distinctJoins, $this->collectionStrategy);
        $fetchJoinCollection = $this->requiresDistinct($target, $query, $settings['distinct_joins']);
        if ($fetchJoinCollection && $target instanceof QueryBuilder && 'doctrine' !== $settings['collection_strategy']
            && !$query->hasHint(self::HINT_FETCH_JOIN_COLLECTION) && null !== ($identifier = CollectionPage::identifier($target))) {
            $window = (clone $target)->setFirstResult($query->getFirstResult())->setMaxResults($query->getMaxResults());

            return new \ArrayIterator(CollectionPage::fetch($window, $identifier)[0]);
        }

        return $this->createPaginator($query, $fetchJoinCollection)->getIterator();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function count(mixed $target, array $options = []): int
    {
        $query = $target instanceof QueryBuilder ? $target->getQuery() : $target;
        \assert($query instanceof Query);

        $settings = SqlOptions::resolve($options['sql_cursor'] ?? [], $this->distinctJoins, $this->collectionStrategy);
        $fetchJoinCollection = $this->requiresDistinct($target, $query, $settings['distinct_joins']);

        if ($fetchJoinCollection && $target instanceof QueryBuilder && 'doctrine' !== $settings['collection_strategy']
            && !$query->hasHint(self::HINT_FETCH_JOIN_COLLECTION) && null !== ($identifier = CollectionPage::identifier($target))) {
            return CollectionPage::count($target, $identifier);
        }

        return \count($this->createPaginator($query, $fetchJoinCollection));
    }

    /** @param array<string,mixed> $options */
    public function canInferFirstPageTotal(QueryBuilder|Query $target, array $options): bool
    {
        if (SqlOptions::canInfer($target)) {
            return true;
        }
        if (!$target instanceof QueryBuilder || !$target->getDQLPart('join')) {
            return false;
        }
        $settings = SqlOptions::resolve($options['sql_cursor'] ?? [], $this->distinctJoins, $this->collectionStrategy);

        return false !== $settings['distinct_joins'] && 'doctrine' !== $settings['collection_strategy']
            && !$target->getQuery()->hasHint(self::HINT_FETCH_JOIN_COLLECTION)
            && null !== CollectionPage::identifier($target);
    }

    private function requiresDistinct(mixed $target, Query $query, bool|string $mode): bool
    {
        if ($query->hasHint(self::HINT_FETCH_JOIN_COLLECTION)) {
            return (bool) $query->getHint(self::HINT_FETCH_JOIN_COLLECTION);
        }

        return $target instanceof QueryBuilder ? JoinStrategy::requiresDistinct($target, $mode) : JoinStrategy::queryRequiresDistinct($query, $mode);
    }

    /**
     * @return Paginator<mixed>
     */
    protected function createPaginator(Query $query, bool $fetchJoinCollection): Paginator
    {
        return new Paginator($query, $fetchJoinCollection);
    }

    public function supports(mixed $target, ?PaginationInterface $pagination = null): bool
    {
        return \class_exists('Doctrine\ORM\Tools\Pagination\Paginator')
            && ($target instanceof Query || $target instanceof QueryBuilder);
    }
}
