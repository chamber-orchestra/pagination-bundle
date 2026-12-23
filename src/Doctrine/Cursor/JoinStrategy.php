<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\AST;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

final class JoinStrategy
{
    /** @var \WeakMap<EntityManagerInterface,array<string,bool>>|null */
    private static ?\WeakMap $directQueries = null;

    public static function queryRequiresDistinct(Query $query, bool|string $mode): bool
    {
        $dql = $query->getDQL();
        if (false === $mode || null === $dql || !\preg_match('/\bJOIN\b/i', $dql)) {
            return false;
        }
        if (true === $mode) {
            return true;
        }

        // Parsing a direct Query rebuilds Doctrine's AST. Cache only the decision, never parameters or rows.
        $em = $query->getEntityManager();
        self::$directQueries ??= new \WeakMap();
        $cache = self::$directQueries[$em] ?? [];
        $key = \hash('sha256', $dql);
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $result = self::inspectQuery($query);
        if (\strlen($dql) <= 8192) {
            if (\count($cache) >= 64) {
                \array_shift($cache);
            }
            $cache[$key] = $result;
            self::$directQueries[$em] = $cache;
        }

        return $result;
    }

    private static function inspectQuery(Query $query): bool
    {
        $ast = $query->getAST();
        if (!$ast instanceof AST\SelectStatement || 1 !== \count($ast->fromClause->identificationVariableDeclarations)) {
            return true;
        }
        $declaration = $ast->fromClause->identificationVariableDeclarations[0];
        if (!$declaration instanceof AST\IdentificationVariableDeclaration || null === ($root = $declaration->rangeVariableDeclaration)) {
            return true;
        }
        $classes = [$root->aliasIdentificationVariable => $root->abstractSchemaName];
        foreach ($declaration->joins as $join) {
            if (!$join instanceof AST\Join || !($association = $join->joinAssociationDeclaration) instanceof AST\JoinAssociationDeclaration) {
                return true;
            }
            $path = $association->joinAssociationPathExpression;
            if (!isset($classes[$path->identificationVariable])) {
                return true;
            }
            $meta = $query->getEntityManager()->getClassMetadata($classes[$path->identificationVariable]);
            if (!$meta->isSingleValuedAssociation($path->associationField)) {
                return true;
            }
            $classes[$association->aliasIdentificationVariable] = $meta->getAssociationTargetClass($path->associationField);
        }

        return false;
    }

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
