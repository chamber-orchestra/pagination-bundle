<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Paginator;

use ChamberOrchestra\PaginationBundle\Elasticsearch\CursorSort;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchResult;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Exception\PageOutOfRangeException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationUtil;

final class ElasticsearchPaginator extends AbstractPaginator
{
    private const int MAX_CURSOR_BYTES = 8192;

    /** @param array<string,mixed> $cursorDefaults */
    public function __construct(
        private readonly bool $enabled = false,
        private readonly int $maxResultWindow = 10000,
        private readonly ?bool $trackTotalHits = null,
        private readonly array $cursorDefaults = [],
    ) {
    }

    public function supports(mixed $target, ?PaginationInterface $pagination = null): bool
    {
        return $target instanceof ElasticsearchSearch;
    }

    public function count(mixed $target, array $options = []): int
    {
        throw new \BadMethodCallException('Elasticsearch totals come from the search response.');
    }

    public function paginate(mixed $target, PaginationInterface $pagination, array $options = []): ElasticsearchResult
    {
        if (!$target instanceof ElasticsearchSearch) {
            throw new InvalidOptionsException('Expected an ElasticsearchSearch.');
        }
        $extended = $pagination instanceof ExtendedPaginationInterface;
        [$window, $track, $backward, $tieBreaker, $managed, $keepAlive] = $this->settings($options['elasticsearch'] ?? [], $extended);
        $params = $target->params;
        $body = $params['body'] ?? [];
        if (!\is_array($body)) {
            throw new InvalidOptionsException('Expected an Elasticsearch request body array.');
        }
        // Request URL parameters can override body options. Own both locations.
        foreach (['size', 'from', 'search_after', 'track_total_hits'] as $key) {
            unset($params[$key], $body[$key]);
        }
        $limit = $pagination->getLimit();
        $cursor = $pagination instanceof CursorPaginationInterface;
        $offset = $cursor ? 0 : PaginationUtil::getOffset($pagination);
        if ($limit < 1 || $offset > $window - $limit || ($cursor && $limit === $window)) {
            throw new PageOutOfRangeException('Elasticsearch request exceeds max_result_window.');
        }
        $body['size'] = $cursor ? $limit + 1 : $limit;
        $body['track_total_hits'] = $track;
        $reverse = false;
        $position = null;
        $arity = 0;
        $pit = null;
        if ($cursor) {
            $sort = $body['sort'] ?? [];
            if (!\is_array($sort) || !\array_is_list($sort) || isset($params['sort']) || ([] === $sort && null === $tieBreaker && !$managed && !isset($body['pit']))) {
                throw new InvalidOptionsException('Cursor searches require an ordered body.sort with a stable tie-breaker.');
            }
            if ($managed) {
                $pit = $target->pointInTime;
                if (null === $pit || isset($body['pit'])) {
                    throw new InvalidOptionsException('Managed PIT requires a PointInTime session and no manual body.pit.');
                }
            }
            $position = $pagination->getPosition();
            $reverse = \is_string($position) && \str_starts_with($position, 'before:');
            if ($reverse && !$backward) {
                throw new InvalidOptionsException('Reverse Elasticsearch cursors are disabled.');
            }
            $body['sort'] = CursorSort::prepare($sort, $tieBreaker, null !== $pit || isset($body['pit']), $reverse);
            $arity = \count($body['sort']);
            if (null !== $position) {
                $body['search_after'] = self::decodeCursor($reverse ? \substr($position, 7) : $position, $arity);
            }
            if (null !== $pit) {
                $body['pit'] = ['id' => $pit->acquire($params, $keepAlive, null !== $position), 'keep_alive' => $keepAlive];
                unset($params['index'], $params['routing'], $params['preference'], $params['ignore_unavailable'], $params['allow_no_indices'], $params['expand_wildcards']);
            }
        } else {
            $body['from'] = $offset;
        }
        $params['body'] = $body;
        try {
            $page = ($target->search)($params);
            if (null !== $pit && isset($page['pit_id'])) {
                $pit->renew($page['pit_id']);
            }
            self::validatePage($page, $body['size']);
            $hits = $page['hits']['hits'];
            $next = $previous = null;
            if ($cursor && [] !== $hits) {
                $more = \count($hits) > $limit;
                if ($more) {
                    $extra = \array_pop($hits);
                    if (isset($extra['sort']) && $extra['sort'] === ($hits[$limit - 1]['sort'] ?? null)) {
                        throw new \UnexpectedValueException('Ambiguous search boundary. Configure a unique tie_breaker or a PIT.');
                    }
                }
                if ($reverse) {
                    $hits = \array_reverse($hits);
                }
                if ($more || $reverse) {
                    $page['hits']['hits'] = $hits;
                }
                if ($reverse || $more) {
                    $next = self::encodeCursor($hits[\count($hits) - 1]['sort'] ?? null, $arity);
                }
                if ($backward && ($reverse ? $more : null !== $position)) {
                    $previous = 'before:'.self::encodeCursor($hits[0]['sort'] ?? null, $arity);
                }
            }
            if ($extended) {
                $total = $page['hits']['total'] ?? null;
                if (\is_array($total)) {
                    $total = 'eq' === ($total['relation'] ?? null) ? ($total['value'] ?? null) : null;
                }
                if (!\is_int($total) || $total < 0) {
                    throw new \UnexpectedValueException('Extended pagination requires an exact Elasticsearch total.');
                }
                $pagination->setElementsCount($total);
            }
            if ($cursor) {
                $pagination->setNextCursor($next);
                $pagination->setPreviousCursor($previous);
            }
            $result = new ElasticsearchResult($page);
        } catch (\Throwable $failure) {
            try {
                $pit?->close();
            } catch (\Throwable) {
                // Preserve the original search error. The PIT also has a finite TTL.
            }
            throw $failure;
        }
        if (null === $next && null === $previous) {
            $pit?->close();
        }

        return $result;
    }

    private static function encodeCursor(mixed $tuple, int $arity): string
    {
        if (!self::isTuple($tuple) || \count($tuple) !== $arity) {
            throw new \UnexpectedValueException('Missing Elasticsearch sort tuple.');
        }
        $value = \json_encode($tuple, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (\strlen($value) > self::MAX_CURSOR_BYTES) {
            throw new \UnexpectedValueException('Elasticsearch sort tuple is too large.');
        }

        return $value;
    }

    /**
     * @phpstan-assert array{hits: array{hits: list<array<mixed>>, ...}, ...} $page
     */
    private static function validatePage(mixed $page, int $size): void
    {
        if (!\is_array($page) || !\is_array($page['hits'] ?? null)) {
            throw new \UnexpectedValueException('Missing Elasticsearch hits.');
        }
        $shards = $page['_shards'] ?? [];
        $hits = $page['hits']['hits'] ?? null;
        if (isset($page['error']) || ($page['timed_out'] ?? false) || ($page['terminated_early'] ?? false)
            || !\is_array($shards) || ($shards['failed'] ?? 0)
            || !\is_array($hits) || !\array_is_list($hits) || \count($hits) > $size) {
            throw new \UnexpectedValueException('Expected a complete Elasticsearch page.');
        }
        foreach ($hits as $hit) {
            if (!\is_array($hit)) {
                throw new \UnexpectedValueException('Invalid Elasticsearch hit.');
            }
        }
    }

    /** @return array{positive-int,bool,bool,?string,bool,string} */
    private function settings(mixed $options, bool $extended): array
    {
        if (\is_bool($options)) {
            $options = ['enabled' => $options];
        }
        $defaults = ['enabled' => $this->enabled, 'max_result_window' => $this->maxResultWindow, 'track_total_hits' => $this->trackTotalHits, 'backward' => false, 'tie_breaker' => null, 'pit' => false, 'pit_keep_alive' => '1m'];
        if (!\is_array($options) || \array_diff_key($options, $defaults)) {
            throw new InvalidOptionsException('Invalid Elasticsearch options.');
        }
        $options += $this->cursorDefaults + $defaults;
        if (true !== $options['enabled']) {
            throw new InvalidOptionsException('Elasticsearch pagination is disabled.');
        }
        $window = $options['max_result_window'];
        $track = $options['track_total_hits'] ?? $extended;
        if (!\is_int($window) || $window < 1 || !\is_bool($track) || ($extended && !$track)) {
            throw new InvalidOptionsException('Expected a positive result window and exact tracking for extended pagination.');
        }

        $tie = $options['tie_breaker'];
        $keep = $options['pit_keep_alive'];
        if (!\is_bool($options['backward']) || !\is_bool($options['pit'])
            || (null !== $tie && (!\is_string($tie) || '' === \trim($tie) || \str_starts_with($tie, '_')))
            || !\is_string($keep) || !\preg_match('/^[1-9][0-9]*(?:ms|s|m|h|d)$/D', $keep)) {
            throw new InvalidOptionsException('Invalid Elasticsearch cursor settings.');
        }

        return [$window, $track, $options['backward'], $tie, $options['pit'], $keep];
    }

    /** @return non-empty-list<scalar|null> */
    private static function decodeCursor(mixed $position, int $arity): array
    {
        if (\is_string($position) && \strlen($position) <= self::MAX_CURSOR_BYTES) {
            try {
                $tuple = \json_decode($position, false, 3, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new InvalidOptionsException('Invalid Elasticsearch cursor.', previous: $e);
            }
            if (self::isTuple($tuple) && \count($tuple) === $arity) {
                return $tuple;
            }
        }
        throw new InvalidOptionsException('Invalid Elasticsearch cursor.');
    }

    /** @phpstan-assert-if-true non-empty-list<scalar|null> $tuple */
    private static function isTuple(mixed $tuple): bool
    {
        if (!\is_array($tuple) || [] === $tuple || !\array_is_list($tuple)) {
            return false;
        }
        foreach ($tuple as $value) {
            if ((null !== $value && !\is_scalar($value)) || (\is_float($value) && !\is_finite($value))) {
                return false;
            }
        }

        return true;
    }
}
