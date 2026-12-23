<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

final class JoinStrategy
{
    public static function requiresDistinct(QueryBuilder $qb, bool|string $mode): bool
    {
        /** @var array<string,list<Join>> $joins */
        $joins = $qb->getDQLPart('join');
        if ([] === $joins || false === $mode) {
            return false;
        }
        if (true === $mode || 1 !== \count($qb->getRootAliases())) {
            return true;
        }
        $em = $qb->getEntityManager();
        $classes = [$qb->getRootAliases()[0] => $qb->getRootEntities()[0]];
        foreach ($joins as $group) {
            foreach ($group as $join) {
                $path = \explode('.', $join->getJoin(), 2);
                $alias = $join->getAlias();
                if (null === $alias || !isset($path[1], $classes[$path[0]])) {
                    return true;
                }
                $meta = $em->getClassMetadata($classes[$path[0]]);
                if (!$meta->isSingleValuedAssociation($path[1])) {
                    return true;
                }
                $classes[$alias] = $meta->getAssociationTargetClass($path[1]);
            }
        }

        return false;
    }
}
