<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;

final class CursorSort
{
    /**
     * @param list<mixed> $sort
     *
     * @return list<mixed>
     */
    public static function prepare(array $sort, ?string $tieBreaker, bool $pit, bool $reverse): array
    {
        $fields = [];
        $specs = [];
        foreach ($sort as $entry) {
            $field = \is_string($entry) ? $entry : (\is_array($entry) && 1 === \count($entry) ? \array_key_first($entry) : null);
            if (!\is_string($field) || '' === $field || isset($fields[$field])) {
                throw new InvalidOptionsException('Use one distinct Elasticsearch field per sort entry.');
            }
            $fields[$field] = true;
            $specs[] = [$field, \is_array($entry) ? $entry[$field] : []];
        }
        if (null !== $tieBreaker && !isset($fields[$tieBreaker])) {
            $sort[] = [$tieBreaker => 'asc'];
            $fields[$tieBreaker] = true;
            $specs[] = [$tieBreaker, 'asc'];
        }
        if ($pit && !isset($fields['_shard_doc'])) {
            // PIT adds this implicitly in ascending order. It must reverse too.
            $sort[] = ['_shard_doc' => 'asc'];
            $specs[] = ['_shard_doc', 'asc'];
        }
        if (!$reverse) {
            return $sort;
        }

        $result = [];
        foreach ($specs as [$field, $spec]) {
            if (\is_string($spec)) {
                $spec = ['order' => $spec];
            }
            if (!\is_array($spec) || \in_array($field, ['_script', '_geo_distance', '_doc'], true)) {
                throw new InvalidOptionsException('Reverse pagination requires field sorts.');
            }
            $direction = $spec['order'] ?? ('_score' === $field ? 'desc' : 'asc');
            $spec['order'] = match ($direction) {
                'asc' => 'desc',
                'desc' => 'asc',
                default => throw new InvalidOptionsException('Expected asc or desc.'),
            };
            if (!\in_array($field, ['_score', '_shard_doc'], true)) {
                // Preserve the original multi-value selection and invert null placement.
                $spec['mode'] ??= 'asc' === $direction ? 'min' : 'max';
                $spec['missing'] = match ($spec['missing'] ?? '_last') {
                    '_last' => '_first',
                    '_first' => '_last',
                    default => $spec['missing'],
                };
            }
            $result[] = [$field => 1 === \count($spec) ? $spec['order'] : $spec];
        }

        return $result;
    }
}
