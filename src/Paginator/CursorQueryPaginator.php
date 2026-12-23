<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\Paginator;

use ChamberOrchestra\PaginationBundle\CountCache;
use ChamberOrchestra\PaginationBundle\Cursor\CursorToken;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CompositeOrder;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CursorTimestamp;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\JoinStrategy;
use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

class CursorQueryPaginator extends AbstractPaginator
{
    /**
     * Prefix of a cursor that points to the page BEFORE the given id (plain cursors are "after").
     * An id that itself starts with this prefix cannot be used as a plain forward cursor.
     */
    public const BEFORE = 'before:';

    /** @param array<string,mixed> $signing */
    public function __construct(
        private readonly bool $composite = false,
        private readonly bool|string $distinctJoins = 'auto',
        private readonly ?CountCache $countCache = null,
        private readonly bool $bound = true,
        private readonly array $signing = [],
    ) {
    }

    public function supports(mixed $target, ?PaginationInterface $pagination = null): bool
    {
        return $target instanceof QueryBuilder && $pagination instanceof CursorPaginationInterface;
    }

    public function count(mixed $target, array $options = []): int
    {
        if (!$target instanceof QueryBuilder) {
            throw new InvalidArgumentException('Expected a Doctrine QueryBuilder.');
        }
        $calculate = static function () use ($target): int {
            $base = clone $target;
            $base->setFirstResult(null)->setMaxResults(null);

            return \count(new Paginator($base, true));
        };

        return null !== $this->countCache && isset($options['count_cache'])
            ? $this->countCache->resolve($options['count_cache'], $calculate, self::class)
            : $calculate();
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

        $settings = $options['sql_cursor'] ?? [];
        if (!\is_array($settings) || \array_diff_key($settings, ['composite' => true, 'distinct_joins' => true, 'bound' => true])) {
            throw new InvalidArgumentException('Invalid SQL cursor options.');
        }
        $settings += ['composite' => $this->composite, 'distinct_joins' => $this->distinctJoins, 'bound' => $this->bound];
        if (!\is_bool($settings['composite']) || !\is_bool($settings['bound']) || !\in_array($settings['distinct_joins'], [true, false, 'auto'], true)) {
            throw new InvalidArgumentException('Invalid SQL cursor settings.');
        }
        $limit = $pagination->getLimit();
        $codec = CursorToken::forCall($this->signing, $options['cursor_signing'] ?? [], static fn (): string => self::queryContext($target));
        $rawPosition = $pagination->getPosition();
        $cursor = \is_string($rawPosition) ? $rawPosition : null;
        if (null !== $codec && null !== $cursor) {
            $cursor = $codec->decode($cursor);
        }
        $backward = null !== $cursor && \str_starts_with($cursor, self::BEFORE);
        if ($backward) {
            $cursor = \substr($cursor, \strlen(self::BEFORE));
        }

        // clone: never accumulate cursor predicates/parameters or keep a stale offset on the caller's builder
        $base = $target;
        $target = clone $target;
        $target->setFirstResult(null);
        $target->setMaxResults(null);
        $joined = JoinStrategy::requiresDistinct($target, $settings['distinct_joins']);
        if ($settings['composite'] && \count($parts = CompositeOrder::parts($target)) > 1) {
            $cursorGetter = CompositeOrder::apply($target, $parts, $cursor, $backward, function (string $field) use ($target): void {
                $this->assertUnique($target, $field);
            }, $settings['bound']);
        } else {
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
            $this->applyCursor($target, $cursorField, $cursor, $backward);
        }
        if ($pagination instanceof ExtendedPaginationInterface) {
            $pagination->setElementsCount($this->count($base, $options));
        }
        $target->setMaxResults(\min($limit, \PHP_INT_MAX - 1) + 1);
        // Doctrine first selects distinct root IDs, then loads all joined rows for these IDs.
        /** @var array<array-key, object> $results */
        $results = $joined ? \iterator_to_array((new Paginator($target, true))->getIterator(), false) : $target->getQuery()->getResult();
        $hasMore = \count($results) > $limit;

        if ($hasMore) {
            \array_pop($results);
        }

        // INDEX BY may hydrate an associative array. Expose a list in display order.
        $results = \array_values($backward ? \array_reverse($results) : $results);
        if ([] !== $results) {
            $hasPrevious = $backward ? $hasMore : null !== $cursor;
            $hasNext = $backward || $hasMore;
            /** @var \Stringable|string|int|null $firstId */
            $firstId = $hasPrevious ? $cursorGetter($results[0]) : null;
            /** @var \Stringable|string|int|null $lastId */
            $lastId = $hasNext
                ? ($hasPrevious && 1 === \count($results) ? $firstId : $cursorGetter($results[\count($results) - 1]))
                : null;
            $previous = $hasPrevious ? self::BEFORE.$firstId : null;
            $next = $hasNext ? (string) $lastId : null;
        } elseif (null !== $cursor) {
            // stale/deleted cursor or past the last row: keep a way back to where the cursor points
            $previous = $backward ? null : self::BEFORE.$cursor;
            $next = $backward ? $cursor : null;
        } else {
            if (null !== $pagination->getPreviousCursor()) {
                $pagination->setPreviousCursor(null);
            }
            if (null !== $pagination->getNextCursor()) {
                $pagination->setNextCursor(null);
            }

            return $results;
        }
        $pagination->setPreviousCursor(null !== $previous && null !== $codec ? $codec->encode($previous) : $previous);
        $pagination->setNextCursor(null !== $next && null !== $codec ? $codec->encode($next) : $next);

        return $results;
    }

    private static function queryContext(QueryBuilder $qb): string
    {
        $bindings = [];
        foreach ($qb->getParameters() as $parameter) {
            $bindings[$parameter->getName()] = [$parameter->getType(), self::scopeValue($parameter->getValue())];
        }
        \ksort($bindings);

        // Only hash a local representation. Never deserialize a cursor.
        return 'sql:'.\hash('sha256', \serialize([$qb->getDQL(), $bindings]));
    }

    private static function scopeValue(mixed $value): mixed
    {
        return match (true) {
            null === $value, \is_scalar($value), $value instanceof \UnitEnum => $value,
            \is_array($value) => \array_map(self::scopeValue(...), $value),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s.uP'),
            $value instanceof \Symfony\Component\Uid\AbstractUid => (string) $value,
            default => throw new \ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException('Use scalar identifiers instead of objects for signed query parameters.'),
        };
    }

    private function applyCursor(QueryBuilder $qb, string $field, ?string $cursor, bool $backward): void
    {
        $parts = CompositeOrder::parts($qb);
        // single-value cursor: the ONLY sort must be the cursor field, otherwise rows are skipped/repeated
        if (1 !== \count($parts) || !\preg_match('/^'.\preg_quote($field, '/').' (ASC|DESC)$/iD', $parts[0], $m)) {
            throw new InvalidArgumentException(\sprintf('Cursor pagination requires the query to be ordered by exactly one expression, the unique "cursor_field" "%s" (e.g. ->orderBy("%1$s", "ASC")).', $field));
        }
        $this->assertUnique($qb, $field);

        $isDesc = 'DESC' === \strtoupper($m[1]);

        if ($backward) {
            // walk away from the cursor, i.e. against the display order
            $qb->resetDQLPart('orderBy');
            $qb->addOrderBy($field, $isDesc ? 'ASC' : 'DESC');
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

        if (CursorTimestamp::fractional($mapping->type, $cursor, $em->getConnection()->getDatabasePlatform())) {
            return [$cursor, \Doctrine\DBAL\Types\Types::STRING];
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
}
