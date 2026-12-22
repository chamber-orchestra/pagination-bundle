<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\Paginator;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\QueryBuilder;

class CursorQueryPaginator extends AbstractPaginator
{
    /**
     * Prefix of a cursor that points to the page BEFORE the given id (plain cursors are "after").
     * An id that itself starts with this prefix cannot be used as a plain forward cursor.
     */
    public const BEFORE = 'before:';

    public function supports(mixed $target, ?PaginationInterface $pagination = null): bool
    {
        return $target instanceof QueryBuilder && $pagination instanceof CursorPaginationInterface;
    }

    public function count(mixed $target, array $options = []): int
    {
        throw new \BadMethodCallException('Cursor pagination does not support counting.');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<object>
     */
    public function paginate(mixed $target, PaginationInterface $pagination, array $options = []): iterable
    {
        if (!$target instanceof QueryBuilder || !$pagination instanceof CursorPaginationInterface) {
            throw new InvalidArgumentException('CursorQueryPaginator requires a QueryBuilder target and CursorPaginationInterface pagination.');
        }

        if (!isset($options['cursor_field'])) {
            throw new InvalidArgumentException('The "cursor_field" option is required for cursor pagination.');
        }

        if (!isset($options['cursor_getter']) || !$options['cursor_getter'] instanceof \Closure) {
            throw new InvalidArgumentException('The "cursor_getter" option must be a Closure for cursor pagination.');
        }

        /** @var string $cursorField */
        $cursorField = $options['cursor_field'];
        /** @var \Closure(object): mixed $cursorGetter */
        $cursorGetter = $options['cursor_getter'];
        $limit = $pagination->getLimit();
        $rawPosition = $pagination->getPosition();
        $cursor = \is_string($rawPosition) ? $rawPosition : null;
        $backward = null !== $cursor && \str_starts_with($cursor, self::BEFORE);
        if ($backward) {
            $cursor = \substr($cursor, \strlen(self::BEFORE));
        }

        // clone: never accumulate cursor predicates/parameters or keep a stale offset on the caller's builder
        $target = clone $target;
        $target->setFirstResult(null);
        $this->applyCursor($target, $cursorField, $cursor, $limit, $backward);

        /** @var list<object> $results */
        $results = $target->getQuery()->getResult();
        $hasMore = \count($results) > $limit;

        if ($hasMore) {
            \array_pop($results);
        }

        if ($backward) {
            // the backward query ran in reversed order: restore the display order
            $results = \array_reverse($results);
        }

        if (\count($results) > 0) {
            $first = $results[0];
            $last = $results[\count($results) - 1];

            /** @var \Stringable|string $firstId */
            $firstId = $cursorGetter($first);
            /** @var \Stringable|string $lastId */
            $lastId = $cursorGetter($last);

            // after a backward step there is always a later page (the one we came from)
            $hasPrevious = $backward ? $hasMore : null !== $cursor;
            $pagination->setPreviousCursor($hasPrevious ? self::BEFORE.$firstId : null);
            $pagination->setNextCursor($backward || $hasMore ? (string) $lastId : null);
        } elseif (null !== $cursor) {
            // stale/deleted cursor or past the last row: keep a way back to where the cursor points
            $pagination->setPreviousCursor($backward ? null : self::BEFORE.$cursor);
            $pagination->setNextCursor($backward ? $cursor : null);
        }

        return $results;
    }

    private function applyCursor(QueryBuilder $qb, string $field, ?string $cursor, int $limit, bool $backward): void
    {
        $parts = $this->orderParts($qb);
        // single-value cursor: the ONLY sort must be the cursor field, otherwise rows are skipped/repeated
        if (1 !== \count($parts) || !\preg_match('/^'.\preg_quote($field, '/').' (ASC|DESC)$/i', $parts[0], $m)) {
            throw new InvalidArgumentException(\sprintf('Cursor pagination requires the query to be ordered by exactly one expression, the unique "cursor_field" "%s" (e.g. ->orderBy("%1$s", "ASC")).', $field));
        }
        $this->assertUnique($qb, $field);

        $isDesc = 'DESC' === \strtoupper($m[1]);

        if ($backward) {
            // walk away from the cursor, i.e. against the display order
            $qb->resetDQLPart('orderBy');
            foreach ($parts as $part) {
                [$expr, $dir] = \explode(' ', $part, 2);
                $qb->addOrderBy($expr, 'DESC' === $dir ? 'ASC' : 'DESC');
            }
        }

        if (null !== $cursor) {
            // Leave missing filter bindings for Doctrine to report, even for :cursor.
            $dql = $qb->getDQL();
            $parameter = 'cursor';
            for ($i = 1; null !== $qb->getParameter($parameter) || \str_contains($dql, ':'.$parameter); ++$i) {
                $parameter = 'cursor_'.$i;
            }

            // forward in DESC order and backward in ASC order both mean "smaller than the cursor"
            $expr = $isDesc !== $backward
                ? $qb->expr()->lt($field, ':'.$parameter)
                : $qb->expr()->gt($field, ':'.$parameter);

            $qb
                ->andWhere($expr)
                ->setParameter($parameter, ...$this->bindable($qb, $field, $cursor));
        }

        // min(): limit + 1 must stay an int for PHP_INT_MAX
        $qb->setMaxResults(\min($limit, \PHP_INT_MAX - 1) + 1);
    }

    /**
     * The cursor travels as a string; a mapped root-entity field is bound as its PHP value with its DBAL type
     * (e.g. a Symfony Ulid/Uuid for a binary column), otherwise the string is compared against the raw column.
     *
     * @return array{mixed, 1?: string}
     */
    private function bindable(QueryBuilder $qb, string $field, string $cursor): array
    {
        $roots = $qb->getRootAliases();
        if (!\preg_match('/^(\w+)\.(\w+)$/', $field, $m) || ($roots[0] ?? null) !== $m[1]) {
            return [$cursor];
        }

        $em = $qb->getEntityManager();
        $meta = $em->getClassMetadata($qb->getRootEntities()[0]);
        if (!$meta->hasField($m[2])) {
            return [$cursor];
        }

        $mapping = $meta->getFieldMapping($m[2]);
        if (null !== ($mapping->enumType ?? null)) {
            return [$cursor];
        }

        $type = Type::getType($mapping->type);

        return [$type->convertToPHPValue($cursor, $em->getConnection()->getDatabasePlatform()), $mapping->type];
    }

    /** Rejects a root-entity field that is neither the sole identifier nor mapped unique; other expressions are trusted. */
    private function assertUnique(QueryBuilder $qb, string $field): void
    {
        $roots = $qb->getRootAliases();
        if (!\preg_match('/^(\w+)\.(\w+)$/', $field, $m) || ($roots[0] ?? null) !== $m[1]) {
            return;
        }

        $meta = $qb->getEntityManager()->getClassMetadata($qb->getRootEntities()[0]);
        if (!$meta->hasField($m[2]) || [$m[2]] === $meta->getIdentifierFieldNames()) {
            return;
        }

        // NULL never compares with < or >, so a nullable cursor column silently drops rows after the NULLs
        if ($meta->getFieldMapping($m[2])->nullable ?? false) {
            throw new InvalidArgumentException(\sprintf('The "cursor_field" "%s" must not be nullable (NULL values cannot be compared by a cursor).', $field));
        }

        if (!($meta->getFieldMapping($m[2])->unique ?? false) && !$this->hasSingleColumnUnique($meta, $m[2])) {
            throw new InvalidArgumentException(\sprintf('The "cursor_field" "%s" must be unique (identifier or NOT NULL unique column); a non-unique value skips rows between pages.', $field));
        }
    }

    /**
     * A `#[ORM\UniqueConstraint]` over this one column alone makes it unique as well as `unique: true` on the column; partial ones (`where` option) do not count.
     *
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $meta
     */
    private function hasSingleColumnUnique(\Doctrine\ORM\Mapping\ClassMetadata $meta, string $field): bool
    {
        $column = $meta->getColumnName($field);
        foreach ($meta->table['uniqueConstraints'] ?? [] as $constraint) {
            // a partial constraint (WHERE ...) is unique only for a subset of rows
            if (!empty($constraint['options']['where'])) {
                continue;
            }
            if ([$column] === \array_values($constraint['columns'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> "expr DIR" parts of the ORDER BY clause
     */
    private function orderParts(QueryBuilder $qb): array
    {
        $parts = [];
        /** @var \Doctrine\ORM\Query\Expr\OrderBy[] $orderByParts */
        $orderByParts = $qb->getDQLPart('orderBy');
        foreach ($orderByParts as $orderBy) {
            foreach ($orderBy->getParts() as $part) {
                $parts[] = (string) $part;
            }
        }

        return $parts;
    }
}
