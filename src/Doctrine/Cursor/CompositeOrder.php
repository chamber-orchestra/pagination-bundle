<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;

/** Only the server's mapped ORDER BY expressions enter DQL. */
final class CompositeOrder
{
    private const int MAX_BYTES = 8192;

    /**
     * @param list<string>          $parts
     * @param \Closure(string):void $assertUnique
     *
     * @return \Closure(object,array<mixed>=):string
     */
    public static function apply(QueryBuilder $qb, array $parts, ?string $cursor, bool $backward, \Closure $assertUnique, bool $bound = true): \Closure
    {
        $root = $qb->getRootAliases()[0] ?? null;
        if (null === $root || \count($parts) < 2 || \count($parts) > 16) {
            throw new InvalidArgumentException('Expected two to sixteen mapped cursor fields.');
        }
        $em = $qb->getEntityManager();
        $metadata = $em->getClassMetadata($qb->getRootEntities()[0]);
        $platform = $em->getConnection()->getDatabasePlatform();
        $columns = [];
        foreach ($parts as $part) {
            if (!\preg_match('/^'.\preg_quote($root, '/').'\.(\w+) (ASC|DESC)$/iD', $part, $match)
                || isset($columns[$match[1]]) || !$metadata->hasField($match[1])) {
                throw new InvalidArgumentException('Use distinct mapped root fields with explicit ASC or DESC.');
            }
            $mapping = $metadata->getFieldMapping($match[1]);
            if ($mapping->nullable || null !== ($mapping->enumType ?? null)) {
                throw new InvalidArgumentException('Composite cursor fields must be non-null scalar fields.');
            }
            $columns[$match[1]] = [$mapping->type, ('DESC' === \strtoupper($match[2])) !== $backward];
        }
        $assertUnique($root.'.'.\array_key_last($columns));
        $values = null;
        if (null !== $cursor) {
            if (\strlen($cursor) > self::MAX_BYTES) {
                throw new InvalidArgumentException('Oversized SQL cursor.');
            }
            try {
                $values = \json_decode($cursor, false, 3, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new InvalidArgumentException('Malformed composite cursor.', previous: $e);
            }
            if (!\is_array($values) || \count($values) !== \count($columns)) {
                throw new InvalidArgumentException('Unexpected composite cursor width.');
            }
        }
        $dql = $qb->getDQL();
        // Object hydration reuses already managed entities, whose in-memory field values
        // may differ from stored values (for example, a timestamp rounded during flush).
        // Read the ordering values from this same SELECT without refreshing user objects.
        $scalars = [];
        if (!empty($em->getUnitOfWork()->getIdentityMap()[$metadata->rootEntityName])) {
            foreach (\array_keys($columns) as $field) {
                $alias = 'coCursorKey'.\count($scalars);
                while (false !== \stripos($dql, $alias)) {
                    $alias .= '_';
                }
                $scalars[$field] = $alias;
                $qb->addSelect($root.'.'.$field.' AS '.$alias);
            }
        }
        $qb->resetDQLPart('orderBy');
        $prefix = [];
        $branches = [];
        foreach ($columns as $field => [$type, $desc]) {
            $expr = $root.'.'.$field;
            $qb->addOrderBy($expr, $desc ? 'DESC' : 'ASC');
            if (null === $values) {
                continue;
            }
            $value = $values[\count($prefix)];
            if (!\is_scalar($value) || (\is_float($value) && !\is_finite($value))) {
                throw new InvalidArgumentException('Invalid composite cursor value.');
            }
            $name = 'page_key_'.\count($prefix);
            while (null !== $qb->getParameter($name) || \str_contains($dql, ':'.$name)) {
                $name .= '_';
            }
            if (CursorTimestamp::fractional($type, $value, $platform)) {
                $qb->setParameter($name, $value, Types::STRING);
            } else {
                $qb->setParameter($name, self::decodeValue($type, $value, $platform), $type);
            }
            // Let the database seek to the leading key before evaluating the OR branches.
            if ($bound && [] === $prefix) {
                $qb->andWhere($expr.($desc ? ' <= :' : ' >= :').$name);
            }
            $branches[] = '('.\implode(' AND ', [...$prefix, $expr.($desc ? ' < :' : ' > :').$name]).')';
            $prefix[] = $expr.' = :'.$name;
        }
        if ([] !== $branches) {
            $qb->andWhere('('.\implode(' OR ', $branches).')');
        }

        return static function (object $entity, array $row = []) use ($columns, $metadata, $platform, $scalars): string {
            $tuple = [];
            foreach ($columns as $field => [$type]) {
                $value = isset($scalars[$field]) ? $row[$scalars[$field]] : $metadata->getFieldValue($entity, $field);
                if ($value instanceof \DateTimeInterface) {
                    $value = CursorTimestamp::encode($value, $type, $platform);
                } elseif ($value instanceof \Stringable) {
                    $value = (string) $value;
                }
                if (!\is_scalar($value)) {
                    throw new InvalidArgumentException('Unsupported composite cursor value.');
                }
                $tuple[] = $value;
            }
            $encoded = \json_encode($tuple, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            if (\strlen($encoded) > self::MAX_BYTES) {
                throw new InvalidArgumentException('Oversized SQL cursor.');
            }

            return $encoded;
        };
    }

    private static function decodeValue(string $type, string|int|float|bool $value, AbstractPlatform $platform): mixed
    {
        // DBAL assumes trusted database input and may silently coerce malformed integers.
        $valid = match ($type) {
            Types::INTEGER, Types::SMALLINT => \is_int($value),
            Types::BIGINT => \is_int($value) || (\is_string($value) && \preg_match('/^-?[0-9]+$/D', $value)),
            Types::BOOLEAN => \is_bool($value),
            Types::FLOAT, 'smallfloat' => \is_float($value) || \is_int($value),
            Types::DECIMAL, 'number' => \is_numeric($value),
            default => \is_string($value),
        };
        if (!$valid) {
            throw new InvalidArgumentException('Invalid composite cursor field type.');
        }
        try {
            $dbal = Type::getType($type);
            $typed = $dbal->convertToPHPValue($value, $platform);
            if ($typed instanceof \DateTimeInterface && $dbal->convertToDatabaseValue($typed, $platform) !== $value) {
                throw new InvalidArgumentException('Invalid composite cursor date.');
            }

            return $typed;
        } catch (ConversionException|\ValueError|\TypeError $error) {
            throw new InvalidArgumentException('Invalid composite cursor field.', previous: $error);
        }
    }

    /**
     * @return list<string> "expr DIR" parts of the ORDER BY clause
     */
    public static function parts(QueryBuilder $qb): array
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
