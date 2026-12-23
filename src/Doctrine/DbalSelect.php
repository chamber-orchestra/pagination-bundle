<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/** Trusted base select. Order by projected aliases with a unique final key. */
final readonly class DbalSelect
{
    private QueryBuilder $base;

    /** @param array<string,string> $orderBy */
    public function __construct(public Connection $connection, QueryBuilder $query, public array $orderBy)
    {
        if (!\preg_match('/^\s*SELECT\s/i', $query->getSQL()) || !$orderBy || \count($orderBy) > 16) {
            throw new InvalidOptionsException('Expected a DBAL SELECT and one to sixteen ordered fields.');
        }
        foreach ($orderBy as $field => $order) {
            if (!\is_string($field) || !\preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $field) || !\in_array($order, ['ASC', 'DESC'], true)) {
                throw new InvalidOptionsException('Use projected column names with ASC or DESC.');
            }
        }
        $this->base = clone $query;
        $this->base->setFirstResult(0)->setMaxResults(null);
    }

    public function builder(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select('co_page.*')
            ->from('('.$this->base->getSQL().')', 'co_page')
            ->setParameters($this->base->getParameters(), $this->base->getParameterTypes());
    }
}
