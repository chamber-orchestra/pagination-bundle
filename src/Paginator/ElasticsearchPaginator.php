<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Paginator;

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

    public function __construct(
        private readonly bool $enabled = false,
        private readonly int $maxResultWindow = 10000,
        private readonly ?bool $trackTotalHits = null,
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
        [$window, $track] = $this->settings($options['elasticsearch'] ?? [], $extended);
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
        if ($cursor) {
            if (!\is_array($body['sort'] ?? null) || [] === $body['sort'] || !\array_is_list($body['sort']) || isset($params['sort'])) {
                throw new InvalidOptionsException('Cursor searches require an ordered body.sort with a stable tie-breaker.');
            }
            $arity = \count($body['sort']);
            if (isset($body['pit']) && !\array_any($body['sort'], static fn (mixed $sort): bool => '_shard_doc' === $sort || (\is_array($sort) && isset($sort['_shard_doc'])))) {
                ++$arity;
            }
            $position = $pagination->getPosition();
            if (null !== $position) {
                $body['search_after'] = self::decodeCursor($position, $arity);
            }
        } else {
            $body['from'] = $offset;
        }
        $params['body'] = $body;
        $page = ($target->search)($params);
        self::validatePage($page, $body['size']);
        $hits = $page['hits']['hits'];
        $next = null;
        if ($cursor && \count($hits) > $limit) {
            $tuple = $hits[$limit - 1]['sort'] ?? null;
            if (!self::isTuple($tuple) || \count($tuple) !== $arity) {
                throw new \UnexpectedValueException('Missing Elasticsearch sort tuple.');
            }
            $next = \json_encode($tuple, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
            if (\strlen($next) > self::MAX_CURSOR_BYTES) {
                throw new \UnexpectedValueException('Elasticsearch sort tuple is too large.');
            }
            \array_pop($hits);
            $page['hits']['hits'] = $hits;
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
            $pagination->setPreviousCursor(null);
        }

        return new ElasticsearchResult($page);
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

    /** @return array{positive-int,bool} */
    private function settings(mixed $options, bool $extended): array
    {
        if (\is_bool($options)) {
            $options = ['enabled' => $options];
        }
        if (!\is_array($options) || \array_diff_key($options, ['enabled' => true, 'max_result_window' => true, 'track_total_hits' => true])) {
            throw new InvalidOptionsException('Invalid Elasticsearch options.');
        }
        $options += ['enabled' => $this->enabled, 'max_result_window' => $this->maxResultWindow, 'track_total_hits' => $this->trackTotalHits];
        if (true !== $options['enabled']) {
            throw new InvalidOptionsException('Elasticsearch pagination is disabled.');
        }
        $window = $options['max_result_window'];
        $track = $options['track_total_hits'] ?? $extended;
        if (!\is_int($window) || $window < 1 || !\is_bool($track) || ($extended && !$track)) {
            throw new InvalidOptionsException('Expected a positive result window and exact tracking for extended pagination.');
        }

        return [$window, $track];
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
