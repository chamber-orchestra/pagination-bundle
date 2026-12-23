<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Paginator;

use ChamberOrchestra\PaginationBundle\Cursor\CursorToken;
use ChamberOrchestra\PaginationBundle\Elasticsearch\CursorSort;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchResult;
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Elasticsearch\RawSearchPage;
use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Exception\PageOutOfRangeException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationUtil;

final class ElasticsearchPaginator extends AbstractPaginator
{
    private const int MAX_CURSOR_BYTES = 8192;

    /** @param array<string,mixed> $cursorDefaults
     * @param array<string,mixed> $signing
     */
    public function __construct(
        private readonly bool $enabled = false,
        private readonly int $maxResultWindow = 10000,
        private readonly ?bool $trackTotalHits = null,
        private readonly array $cursorDefaults = [],
        private readonly array $signing = [],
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
        $settings = $this->settings($options['elasticsearch'] ?? [], $extended);
        $source = $settings['source_fields'];
        $window = $settings['max_result_window'];
        $backward = $settings['backward'];
        $managed = $settings['pit'];
        $tieBreaker = $settings['tie_breaker'];
        $keepAlive = $settings['pit_keep_alive'];
        $track = $settings['track_total_hits'];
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
        if ([] !== $source) {
            foreach (['_source', '_source_includes', '_source_excludes'] as $key) {
                if (\array_key_exists($key, $params) || \array_key_exists($key, $body)) {
                    throw new InvalidOptionsException('Cannot override an existing source filter.');
                }
            }
            $body['_source'] = $source;
        }
        if ($settings['scan']) {
            if (!$cursor || $extended || $track || isset($body['sort']) || isset($params['sort'])) {
                throw new InvalidOptionsException('Scan requires a basic cursor without sorting or totals.');
            }
            $managed = true;
            $backward = false;
            $tieBreaker = null;
            $body['sort'] = [['_shard_doc' => 'asc']];
        }
        $offset = $cursor ? 0 : PaginationUtil::getOffset($pagination);
        if ($limit < 1 || $offset > $window - $limit || ($cursor && $limit === $window)) {
            throw new PageOutOfRangeException('Elasticsearch request exceeds max_result_window.');
        }
        if ($settings['timeout_ms'] > 0) {
            unset($params['timeout']);
            $body['timeout'] = $settings['timeout_ms'].'ms';
        }
        if ($settings['max_concurrent_shard_requests'] > 0) {
            $params['max_concurrent_shard_requests'] = $settings['max_concurrent_shard_requests'];
        }
        $body['size'] = $cursor ? $limit + 1 : $limit;
        $body['track_total_hits'] = $track;
        $reverse = false;
        $position = null;
        $arity = 0;
        $pit = null;
        $cacheKey = $cached = $codec = null;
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
            // Fingerprint the caller's stable request, before adding direction, PIT ID or paging parameters.
            $scope = $settings['pit_scope'] ?? (\is_array($options['cursor_signing'] ?? null) ? ($options['cursor_signing']['scope'] ?? null) : null);
            if (null !== $pit && (!\is_string($scope) || '' === \trim($scope))) {
                throw new InvalidOptionsException('A managed PIT requires a trusted pit_scope for this principal and search session.');
            }
            $fingerprint = static function () use ($params, $body, $tieBreaker, $managed, $scope, $pit): string {
                unset($params['body'], $body['size'], $body['track_total_hits'], $body['pit'], $body['timeout'], $params['max_concurrent_shard_requests']);

                return 'es:'.\hash('sha256', \json_encode([$params, $body, $tieBreaker, $managed, $scope, $pit?->session()], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            };
            $codec = CursorToken::forCall($this->signing, $options['cursor_signing'] ?? [], $fingerprint);
            $position = $pagination->getPosition();
            if (null !== $codec && null !== $position) {
                if (!\is_string($position)) {
                    throw new InvalidOptionsException('Expected a signed cursor.');
                }
                $position = $codec->decode($position);
            }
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
                $binding = $fingerprint();
                if ($extended && $settings['pit_cache_total']) {
                    $cacheKey = $binding;
                    $saved = $pit->cachedTotal();
                    if (null !== $position && null !== $saved && $cacheKey === $saved['key']) {
                        $cached = $saved['value'];
                        $body['track_total_hits'] = false;
                    }
                }
                $body['pit'] = ['id' => $pit->acquire($params, $keepAlive, null !== $position, $binding), 'keep_alive' => $keepAlive];
                unset($params['index'], $params['routing'], $params['preference'], $params['ignore_unavailable'], $params['allow_no_indices'], $params['expand_wildcards']);
            }
        } else {
            $body['from'] = $offset;
        }
        $params['body'] = $body;
        try {
            $page = ($target->search)($params);
            $raw = null;
            if ($settings['raw_json'] && \is_string($page)) {
                $raw = RawSearchPage::index($page, $limit, $reverse, $target->projection, $settings['single_pass']);
                $page = null !== $raw ? $raw->metadata() : \json_decode($page, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            }
            if (null !== $pit && \is_array($page) && isset($page['pit_id'])) {
                $pit->renew($page['pit_id']);
            }
            self::validatePage($page, $body['size']);
            $hits = $page['hits']['hits'];
            $next = $previous = null;
            $count = $raw?->count() ?? \count($hits);
            if ($count > $body['size']) {
                throw new \UnexpectedValueException('Elasticsearch returned too many hits.');
            }
            if ($cursor && $count > 0) {
                $more = $count > $limit;
                $last = \min($count, $limit) - 1;
                $firstSort = null;
                if ($reverse || ($backward && null !== $position)) {
                    $firstSort = null !== $raw ? $raw->sort(0) : ($hits[0]['sort'] ?? null);
                }
                $lastSort = null !== $raw ? $raw->sort($last) : ($hits[$last]['sort'] ?? null);
                if ($more) {
                    $extra = null !== $raw ? $raw->sort($limit) : ($hits[$limit]['sort'] ?? null);
                    if (null !== $extra && $extra === $lastSort) {
                        throw new \UnexpectedValueException('Ambiguous search boundary. Configure a unique tie_breaker or a PIT.');
                    }
                }
                if (null === $raw && ($more || $reverse)) {
                    if ($more) {
                        \array_pop($hits);
                    }
                    $page['hits']['hits'] = $reverse ? \array_reverse($hits) : $hits;
                }
                if ($reverse || $more) {
                    $next = self::encodeCursor($reverse ? $firstSort : $lastSort, $arity);
                }
                if ($backward && ($reverse ? $more : null !== $position)) {
                    $previous = 'before:'.self::encodeCursor($reverse ? $lastSort : $firstSort, $arity);
                }
            }
            if (null !== $cached) {
                $page['hits']['total'] = ['value' => $cached, 'relation' => 'eq'];
            }
            if ($extended) {
                $total = $page['hits']['total'] ?? null;
                if (\is_array($total)) {
                    $total = 'eq' === ($total['relation'] ?? null) ? ($total['value'] ?? null) : null;
                }
                if (!\is_int($total) || $total < 0) {
                    throw new \UnexpectedValueException('Extended pagination requires an exact Elasticsearch total.');
                }
                if (null !== $cacheKey && null !== $pit) {
                    $pit->rememberTotal($cacheKey, $total);
                }
                $pagination->setElementsCount($total);
            }
            if ($cursor) {
                $pagination->setNextCursor(null !== $codec && null !== $next ? $codec->encode($next) : $next);
                $pagination->setPreviousCursor(null !== $codec && null !== $previous ? $codec->encode($previous) : $previous);
            }
            $result = new ElasticsearchResult($page, $raw?->visible($limit, $reverse), $raw?->projectedJson);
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

    /**
     * @return array{max_result_window:positive-int,track_total_hits:bool,backward:bool,tie_breaker:?string,
     *     pit:bool,pit_keep_alive:string,pit_cache_total:bool,scan:bool,raw_json:bool,source_fields:list<string>,pit_scope:?string,timeout_ms:int,max_concurrent_shard_requests:int,single_pass:bool}
     */
    private function settings(mixed $options, bool $extended): array
    {
        if (\is_bool($options)) {
            $options = ['enabled' => $options];
        }
        $defaults = ['enabled' => $this->enabled, 'max_result_window' => $this->maxResultWindow, 'track_total_hits' => $this->trackTotalHits, 'backward' => false, 'tie_breaker' => null, 'pit' => false, 'pit_keep_alive' => '1m', 'pit_cache_total' => false, 'scan' => false, 'raw_json' => false, 'source_fields' => [], 'pit_scope' => null, 'timeout_ms' => 0, 'max_concurrent_shard_requests' => 0, 'single_pass' => true];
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

        foreach (['timeout_ms', 'max_concurrent_shard_requests'] as $name) {
            if (!\is_int($options[$name]) || $options[$name] < 0 || $options[$name] > 2147483647) {
                throw new InvalidOptionsException('Expected nonnegative search limits.');
            }
        }
        if (!\is_bool($options['single_pass']) || (null !== $options['pit_scope'] && !\is_string($options['pit_scope']))) {
            throw new InvalidOptionsException('Invalid search projection or scope.');
        }
        $source = $options['source_fields'];
        if (!\is_bool($options['pit_cache_total']) || !\is_bool($options['scan']) || !\is_bool($options['raw_json'])
            || !\is_array($source) || !\array_is_list($source)) {
            throw new InvalidOptionsException('Invalid Elasticsearch response settings.');
        }
        foreach ($source as $field) {
            if (!\is_string($field) || '' === \trim($field)) {
                throw new InvalidOptionsException('Expected a list of source fields.');
            }
        }

        return [
            'max_result_window' => $window,
            'track_total_hits' => $track,
            'backward' => $options['backward'],
            'tie_breaker' => $tie,
            'pit' => $options['pit'],
            'pit_keep_alive' => $keep,
            'pit_cache_total' => $options['pit_cache_total'] && null === $options['track_total_hits'],
            'scan' => $options['scan'],
            'raw_json' => $options['raw_json'],
            'source_fields' => $source,
            'timeout_ms' => $options['timeout_ms'],
            'max_concurrent_shard_requests' => $options['max_concurrent_shard_requests'],
            'single_pass' => $options['single_pass'],
            'pit_scope' => $options['pit_scope'],
        ];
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
