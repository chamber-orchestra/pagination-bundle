<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Paginator;

use ChamberOrchestra\PaginationBundle\CountCache;
use ChamberOrchestra\PaginationBundle\Cursor\CursorToken;
use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\SqlTimeout;
use ChamberOrchestra\PaginationBundle\Doctrine\DbalSelect;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationUtil;
use Doctrine\DBAL\Query\QueryBuilder;

final class DbalPaginator extends AbstractPaginator
{
    private const TOTAL = '__co_page_count';

    /** @param array<string,mixed> $signing */
    public function __construct(
        private readonly bool $enabled = false,
        private readonly string $countMode = 'separate',
        private readonly bool $inferTotal = true,
        private readonly int $timeoutMs = 0,
        private readonly array $signing = [],
        private readonly ?CountCache $countCache = null,
    ) {
    }

    public function supports(mixed $target, ?PaginationInterface $pagination = null): bool
    {
        return $target instanceof DbalSelect;
    }

    public function count(mixed $target, array $options = []): int
    {
        [$select,,$timeout] = $this->settings($target, $options);

        return SqlTimeout::run($select->connection, $timeout, fn (): int => $this->total($select, $options));
    }

    private static function countValue(mixed $value): int
    {
        if (!\is_int($value) && !(\is_string($value) && \ctype_digit($value))) {
            throw new \UnexpectedValueException('Invalid total returned by DBAL.');
        }

        return (int) $value;
    }

    /** @param array<string,mixed> $options */
    private function total(DbalSelect $select, array $options): int
    {
        $count = static fn (): int => self::countValue($select->builder()->select('COUNT(*)')->executeQuery()->fetchOne());

        return null !== $this->countCache && isset($options['count_cache']) ? $this->countCache->resolve($options['count_cache'], $count, self::class) : $count();
    }

    /** @param array<string,mixed> $options
     * @return array{DbalSelect,bool,int,bool}
     */
    private function settings(mixed $target, array $options): array
    {
        $input = $options['dbal'] ?? [];
        $defaults = ['enabled' => $this->enabled, 'count_mode' => $this->countMode, 'timeout_ms' => $this->timeoutMs, 'infer_total' => $this->inferTotal];
        if (\is_bool($input)) {
            $input = ['enabled' => $input];
        }
        if (!$target instanceof DbalSelect || !\is_array($input) || \array_diff_key($input, $defaults)) {
            throw new InvalidOptionsException('Invalid DBAL target or settings.');
        }
        $input += $defaults;
        if (true !== $input['enabled'] || !\in_array($input['count_mode'], ['separate', 'window'], true) || !\is_int($input['timeout_ms']) || !\is_bool($input['infer_total'])) {
            throw new InvalidOptionsException('DBAL pagination is disabled or misconfigured.');
        }

        return [$target, 'window' === $input['count_mode'], $input['timeout_ms'], $input['infer_total']];
    }

    /** @return list<array<string,mixed>> */
    public function paginate(mixed $target, PaginationInterface $pagination, array $options = []): array
    {
        [$select,$window,$timeout,$infer] = $this->settings($target, $options);

        return SqlTimeout::run($select->connection, $timeout, fn () => $this->read($select, $pagination, $options, $window, $infer));
    }

    /** @param array<string,mixed> $options
     * @return list<array<string,mixed>>
     */
    private function read(DbalSelect $select, PaginationInterface $page, array $options, bool $window, bool $infer): array
    {
        $qb = $select->builder();
        $cursor = $page instanceof CursorPaginationInterface;
        $limit = $page->getLimit();
        $offset = $cursor ? 0 : PaginationUtil::getOffset($page);
        $useWindow = $window && !$cursor && $page instanceof ExtendedPaginationInterface && !isset($options['count_cache']);
        $codec = null;
        $position = null;
        $reverse = false;
        if ($cursor) {
            foreach ($qb->getParameters() as $name => $_) {
                if (!\is_string($name)) {
                    throw new InvalidOptionsException('Use named parameters for DBAL cursor queries.');
                }
            }
            $codec = CursorToken::forCall($this->signing, $options['cursor_signing'] ?? [], static fn (): string => 'dbal:'.\hash('sha256', \serialize([$qb->getSQL(), $qb->getParameters(), $select->orderBy])));
            $position = $page->getPosition();
            if (null !== $position && !\is_string($position)) {
                throw new InvalidOptionsException('Expected a DBAL cursor.');
            }
            if (null !== $position && null !== $codec) {
                $position = $codec->decode($position);
            }
            $reverse = null !== $position && \str_starts_with($position, 'before:');
        } elseif ($useWindow) {
            $qb->addSelect('COUNT(*) OVER () AS '.self::TOTAL);
        }
        $this->order($qb, $select, $position, $reverse);
        $result = $qb->setFirstResult($offset)->setMaxResults($cursor ? \min($limit, PHP_INT_MAX - 1) + 1 : $limit)->executeQuery();
        if ($useWindow) {
            for ($i = 0; $i < $result->columnCount() - 1; ++$i) {
                if (self::TOTAL === $result->getColumnName($i)) {
                    throw new InvalidOptionsException('Reserved count alias in DBAL select.');
                }
            }
        }
        $rows = $result->fetchAllAssociative();
        $more = $cursor && \count($rows) > $limit;
        if ($more) {
            $extra = $rows[$limit];
            \array_pop($rows);
            if (self::key($extra, $select) === self::key($rows[$limit - 1], $select)) {
                throw new InvalidOptionsException('DBAL cursor ordering must be unique.');
            }
        }
        if ($page instanceof ExtendedPaginationInterface) {
            if ($useWindow && [] !== $rows) {
                $total = self::countValue($rows[0][self::TOTAL]);
                foreach ($rows as &$row) {
                    unset($row[self::TOTAL]);
                }
                unset($row);
            } elseif ($infer && 0 === $offset && null === $position && \count($rows) < $limit && !isset($options['count_cache'])) {
                $total = \count($rows);
            } else {
                $total = $this->total($select, $options);
            }
            $page->setElementsCount($total);
        }
        if ($cursor) {
            if ($reverse) {
                $rows = \array_reverse($rows);
            }
            $prev = $next = null;
            if ([] !== $rows) {
                if ($reverse ? $more : null !== $position) {
                    $prev = 'before:'.self::key($rows[0], $select);
                }
                if ($reverse || $more) {
                    $next = self::key($rows[\count($rows) - 1], $select);
                }
            } elseif (null !== $position) {
                if ($reverse) {
                    $next = \substr($position, 7);
                } else {
                    $prev = 'before:'.$position;
                }
            }
            $page->setPreviousCursor(null !== $prev && null !== $codec ? $codec->encode($prev) : $prev);
            $page->setNextCursor(null !== $next && null !== $codec ? $codec->encode($next) : $next);
        }

        return $rows;
    }

    /** @param array<string,mixed> $row */
    private static function key(array $row, DbalSelect $target): string
    {
        $tuple = [];
        foreach ($target->orderBy as $field => $_) {
            if (!\is_scalar($row[$field] ?? null)) {
                throw new InvalidOptionsException('Expected non-null scalar cursor columns.');
            }
            $tuple[] = $row[$field];
        }
        $json = \json_encode($tuple, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (\strlen($json) > 8192) {
            throw new InvalidOptionsException('Oversized cursor.');
        }

        return $json;
    }

    private function order(QueryBuilder $qb, DbalSelect $select, ?string $position, bool $reverse): void
    {
        $values = null;
        if (null !== $position) {
            try {
                $values = \strlen($position) <= 8199 ? \json_decode($reverse ? \substr($position, 7) : $position, false, 3, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) : null;
            } catch (\JsonException $e) {
                throw new InvalidOptionsException('Malformed DBAL cursor.', previous: $e);
            }
            if (!\is_array($values) || \count($values) !== \count($select->orderBy)) {
                throw new InvalidOptionsException('Invalid DBAL cursor.');
            }
        }
        $prefix = $branches = [];
        $sql = $qb->getSQL();
        foreach ($select->orderBy as $field => $direction) {
            $col = 'co_page.'.$select->connection->getDatabasePlatform()->quoteSingleIdentifier($field);
            $desc = ('DESC' === $direction) !== $reverse;
            $qb->addOrderBy($col, $desc ? 'DESC' : 'ASC');
            if (null === $values) {
                continue;
            }
            $i = \count($prefix);
            $v = $values[$i];
            if (!\is_scalar($v) || (\is_float($v) && !\is_finite($v))) {
                throw new InvalidOptionsException('Invalid DBAL cursor key.');
            }
            $name = 'co_seek_'.$i;
            while (\str_contains($sql, ':'.$name) || \array_key_exists($name, $qb->getParameters())) {
                $name .= '_';
            }
            $qb->setParameter($name, $v);
            if (0 === $i && \count($values) > 1) {
                $qb->andWhere($col.($desc ? ' <= :' : ' >= :').$name);
            }
            $branches[] = '('.\implode(' AND ', [...$prefix, $col.($desc ? ' < :' : ' > :').$name]).')';
            $prefix[] = $col.' = :'.$name;
        }
        if ($branches) {
            $qb->andWhere('('.\implode(' OR ', $branches).')');
        }
    }
}
