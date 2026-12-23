<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

final class SqlOptions
{
    /**
     * @return array{distinct_joins:bool|'auto',collection_strategy:'auto'|'parents_first'|'doctrine',infer_total:bool,composite:bool,bound:bool}
     */
    public static function resolve(mixed $input, bool|string $distinct, string $strategy, bool $infer = true, bool $composite = false, bool $bound = true): array
    {
        $defaults = ['distinct_joins' => $distinct, 'collection_strategy' => $strategy, 'infer_total' => $infer, 'composite' => $composite, 'bound' => $bound];
        if (!\is_array($input) || \array_diff_key($input, $defaults + ['timeout_ms' => true])) {
            throw new InvalidArgumentException('Invalid SQL pagination options.');
        }
        $input += $defaults;
        if (!\in_array($input['distinct_joins'], [true, false, 'auto'], true)
            || !\in_array($input['collection_strategy'], ['auto', 'parents_first', 'doctrine'], true)
            || !\is_bool($input['infer_total']) || !\is_bool($input['composite']) || !\is_bool($input['bound'])) {
            throw new InvalidArgumentException('Invalid SQL pagination settings.');
        }

        return ['distinct_joins' => $input['distinct_joins'], 'collection_strategy' => $input['collection_strategy'], 'infer_total' => $input['infer_total'], 'composite' => $input['composite'], 'bound' => $input['bound']];
    }

    /** Deduplicated, grouped or indexed hydration can produce fewer objects than selected rows. */
    public static function canInfer(QueryBuilder|Query $target): bool
    {
        if ($target instanceof Query) {
            $dql = $target->getDQL();

            return null !== $dql && \preg_match('/^\s*SELECT\s+(\w+)\s+FROM\s+[\w\\\\]+\s+(?:AS\s+)?\1(?:\s+(?:WHERE|ORDER BY)\b|$)/i', $dql)
                && !\preg_match('/\b(?:JOIN|HAVING|GROUP|INDEX)\b/i', $dql);
        }
        $from = $target->getDQLPart('from');
        if (!\is_array($from) || 1 !== \count($from) || !$from[0] instanceof Query\Expr\From || null !== $from[0]->getIndexBy()
            || $target->getDQLPart('join') || $target->getDQLPart('groupBy') || $target->getDQLPart('having')) {
            return false;
        }
        $select = $target->getDQLPart('select');

        return \is_array($select) && 1 === \count($select) && $select[0] instanceof Query\Expr\Select && [$from[0]->getAlias()] === $select[0]->getParts();
    }
}
