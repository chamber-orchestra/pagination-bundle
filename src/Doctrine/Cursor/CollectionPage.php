<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use Doctrine\ORM\Query\Expr\From;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Expr\Select;
use Doctrine\ORM\QueryBuilder;

/** Only remove LEFT joins that populate collections and cannot affect root selection. */
final class CollectionPage
{
    public static function identifier(QueryBuilder $qb): ?string
    {
        /** @var list<From> $from */
        $from = $qb->getDQLPart('from');
        if (1 !== \count($from) || null !== $from[0]->getIndexBy() || $qb->getDQLPart('distinct')
            || $qb->getDQLPart('groupBy') || $qb->getDQLPart('having')) {
            return null;
        }
        $root = $from[0]->getAlias();
        $meta = $qb->getEntityManager()->getClassMetadata($from[0]->getFrom());
        $id = $meta->getIdentifierFieldNames();
        if (1 !== \count($id) || !\in_array($meta->getTypeOfField($id[0]), ['integer', 'smallint', 'string'], true)) {
            return null;
        }
        $field = $root.'.'.$id[0];
        $last = null;
        foreach (CompositeOrder::parts($qb) as $part) {
            if (!\preg_match('/^'.\preg_quote($root, '/').'\.(\w+) (?:ASC|DESC)$/iD', $part, $match) || !$meta->hasField($match[1])) {
                return null;
            }
            $last = $match[1];
        }
        if ($last !== $id[0]) {
            return null;
        }

        /** @var array<string,list<Join>> $groups */
        $groups = $qb->getDQLPart('join');
        if (1 !== \count($groups) || empty($groups[$root])) {
            return null;
        }
        $aliases = [$root];
        $restriction = $qb->getDQLPart('where');
        if (null !== $restriction && !\is_string($restriction) && !$restriction instanceof \Stringable) {
            return null;
        }
        $where = (string) $restriction;
        foreach ($groups[$root] as $join) {
            $alias = $join->getAlias();
            $path = \explode('.', $join->getJoin(), 2);
            if (Join::LEFT_JOIN !== $join->getJoinType() || null !== $join->getCondition() || null !== $join->getIndexBy()
                || $path[0] !== $root || !isset($path[1]) || !$meta->isCollectionValuedAssociation($path[1])
                || null === $alias || \preg_match('/\b'.\preg_quote($alias, '/').'\b/i', $where)) {
                return null;
            }
            $aliases[] = $alias;
        }

        /** @var list<Select> $select */
        $select = $qb->getDQLPart('select');
        $selected = [];
        foreach ($select as $expression) {
            foreach ($expression->getParts() as $part) {
                foreach (\explode(',', (string) $part) as $name) {
                    $selected[] = \trim($name);
                }
            }
        }

        return $aliases === $selected ? $field : null;
    }

    public static function count(QueryBuilder $page, string $field): int
    {
        $roots = (clone $page)->resetDQLPart('join')->resetDQLPart('orderBy')->setFirstResult(null)->setMaxResults(null);

        return (int) $roots->select('COUNT('.$field.')')->getQuery()->getSingleScalarResult();
    }

    /**
     * @return array{array<array-key,mixed>,bool}
     */
    public static function fetch(QueryBuilder $page, string $field, ?int $visible = null): array
    {
        $ids = (clone $page)->resetDQLPart('join')->select($field)->getQuery()->getSingleColumnResult();
        $more = null !== $visible && \count($ids) > $visible;
        if ($more) {
            \array_pop($ids);
        }
        if ([] === $ids) {
            return [[], false];
        }

        $name = 'pagination_parent_ids';
        $dql = $page->getDQL();
        while (null !== $page->getParameter($name) || \str_contains($dql, ':'.$name)) {
            $name .= '_';
        }
        $hydration = (clone $page)->setFirstResult(null)->setMaxResults(null);
        $hydration->andWhere($field.' IN (:'.$name.')')->setParameter($name, $ids);

        $rows = $hydration->getQuery()->getResult();
        if (!\is_array($rows)) {
            throw new \UnexpectedValueException('Expected hydrated Doctrine rows.');
        }

        return [$rows, $more];
    }
}
