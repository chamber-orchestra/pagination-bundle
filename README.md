[![PHP Composer](https://github.com/chamber-orchestra/pagination-bundle/actions/workflows/php.yml/badge.svg)](https://github.com/chamber-orchestra/pagination-bundle/actions/workflows/php.yml)
[![codecov](https://codecov.io/gh/chamber-orchestra/pagination-bundle/graph/badge.svg)](https://codecov.io/gh/chamber-orchestra/pagination-bundle)
[![PHPStan](https://img.shields.io/badge/PHPStan-max-brightgreen)](https://phpstan.org/)
[![Latest Stable Version](https://poser.pugx.org/chamber-orchestra/pagination-bundle/v)](https://packagist.org/packages/chamber-orchestra/pagination-bundle)
[![License](https://poser.pugx.org/chamber-orchestra/pagination-bundle/license)](https://packagist.org/packages/chamber-orchestra/pagination-bundle)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-blue?logo=php)
![Symfony 8](https://img.shields.io/badge/Symfony-8-purple?logo=symfony)

# ChamberOrchestra Pagination Bundle

Symfony bundle for paginating arrays, Doctrine ORM repositories, and Doctrine ORM queries. Ships with a type-based pagination factory, built-in paginators, and Twig rendering helpers.

## Unreleased

Doctrine now supports [composite cursors](#composite-doctrine-cursors), distinct
root pagination over joins and cached totals for extended cursors. The optional
Elasticsearch adapter supports [bidirectional search](#elasticsearch-in-one-search)
and [point-in-time snapshots](#elasticsearch-snapshots-across-http-requests).

## 8.2.5 — Cursor pages

Forward and backward cursor pages return items in display order even when Doctrine indexes the result. Pagination retains filters and query hints. Empty results omit navigation links and page totals use integer arithmetic.

[Changes since v8.2.4](https://github.com/chamber-orchestra/pagination-bundle/compare/v8.2.4...v8.2.5)

## Features

- **Type-based pagination** — `PaginationType` (basic next/prev), `RangeType` (numbered page links with surrounding range), and `ExtendedPaginationType` (next/prev with total counts)
- **Cursor-based pagination** — `CursorType` for keyset pagination using a single cursor value with direction derived from QueryBuilder `orderBy`
- **Auto-resolved cursor fields** — ULID entities automatically resolve `cursor_field` and `cursor_getter` from Doctrine metadata
- **Built-in paginators** — `ArrayPaginator`, `EntityRepositoryPaginator`, `QueryPaginator`, `CursorQueryPaginator` and `ElasticsearchPaginator`
- **Extended pagination** — optional total element count and page count computation for API metadata
- **Twig integration** — `render_pagination()` function with an overridable sliding template
- **Repository trait** — `PaginationEntityRepositoryTrait` adds `list` / `listBy` helpers to Doctrine repositories
- **Autowiring support** — all services are auto-configured and tagged via Symfony DI

## Installation

```bash
composer require chamber-orchestra/pagination-bundle
```

If you are not using Symfony Flex, register the bundle manually:

```php
// config/bundles.php
return [
    ChamberOrchestra\PaginationBundle\ChamberOrchestraPaginationBundle::class => ['all' => true],
];
```

### Optional dependencies

| Package | Purpose |
|---|---|
| `doctrine/orm` + `doctrine/doctrine-bundle` | Doctrine ORM pagination |
| `symfony/uid` | Auto-resolution of ULID cursor fields |
| `twig/twig` | Optional for pagination rendering. Development uses Twig 4 (beta) and CI also covers stable Twig 3.29+. |
| `symfony/yaml` | Required: the translations of the bundle are YAML |

## Optional count cache and Elasticsearch

Count caching, composite SQL cursors, Elasticsearch, reverse search and managed
snapshots are opt-in. SQL cursors automatically detect to-one joins by default. The following example enables caching, composite ordering and search.
Set application defaults in Symfony. Pass overrides in the third argument
of `PagingInterface::paginate()`. Each override applies only to that call.
Keep these settings in server code. Never forward request parameters as the options array.

~~~yaml
# config/packages/chamber_orchestra_pagination.yaml
chamber_orchestra_pagination:
    count_cache:
        enabled: true
        ttl: 60
    sql_cursor:
        composite: true
        distinct_joins: auto
        bound: true
    cursor_signing:
        enabled: false
        # secret: '%env(PAGINATION_CURSOR_SECRET)%'
        ttl: 900
        max_bytes: 16384
    elasticsearch:
        enabled: true
        backward: true
        tie_breaker: null     # Set per index unless all indices share a unique field.
        pit: false
        pit_keep_alive: 1m
        pit_cache_total: false
        source_fields: []
        raw_json: false
        scan: false
        max_result_window: 10000
        # Omit track_total_hits for automatic selection.
~~~

### Signed links for Doctrine and Elasticsearch

By default cursor links keep their original format. To require URL-safe HMAC-SHA256
tokens, set `cursor_signing.enabled` to true and configure a dedicated random
secret of at least 32 bytes using the environment variable above. Pass a trusted
`scope` on each cursor call. Never read the signing options from the client.

~~~php
$scope = hash('sha256', json_encode([
    'products', $tenantId, $userId, $accessRevision, $normalizedFilters, $navigationId,
], JSON_THROW_ON_ERROR));
$rows = $paging->paginate($target, $page, [
    'cursor_signing' => ['scope' => $scope, 'ttl' => 600],
]);
~~~

Use a stable navigation ID throughout a snapshot, including when the PIT ID
rotates. The bundle also binds the signature to the SQL query, ordering and
bound values or the Elasticsearch search parameters. Supply scalar entity IDs
in signed DQL queries. Include implicit Doctrine filters and access rules in
the scope. Reauthorize every request. Signing protects integrity only. Sort
values remain readable. A bad signature, wrong scope, oversized token or expired
link raises `InvalidOptionsException`. Restart from page one after expiry.
With signing enabled, unsigned bookmarks are rejected. Use a trusted per-call
`'cursor_signing' => false` override only on endpoints that allow unsigned links.

### Cache only the Doctrine count

Use a numbered extended type such as `RangeType` with a Doctrine repository,
query or query builder, or use `ExtendedCursorType` with a query builder. The Symfony `cache.app` pool stores the integer total.
A cache hit still runs the page query. Without a key each call gets a live count.

~~~php
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;

$page = $factory->create(RangeType::class, ['page' => 2, 'limit' => 50]);
// $qb already contains the tenant, authorization and application filters.
$key = json_encode([
    'products.visible.v1', $tenantId, $accessScope, $filterValues, $dataRevision,
], JSON_THROW_ON_ERROR);

$items = $paging->paginate($qb, $page, [
    'count_cache' => ['enabled' => true, 'key' => $key, 'ttl' => 30],
]);
$total = $page->getElementsCount();
~~~

- Use a distinct key for each connection, dataset, tenant, effective access scope and normalized set of filters. Include the user ID for user-specific results. Exclude page number, cursor and limit. The bundle cannot infer authorization or implicit database filters. Omit the key whenever isolation is uncertain.
- The TTL is in seconds and must be positive. Cached totals can lag behind inserts, deletes and permission changes. Change the revision in the key after relevant writes or use `['count_cache' => false]` for a fresh count. Bypassing the cache leaves existing entries intact.
- With caching enabled globally, `['count_cache' => ['key' => $key]]` inherits the configured TTL. The standard Doctrine cursor and array paths never use this cache.
- Run `php -d opcache.enable_cli=1 -d opcache.jit=off benchmark/CountCacheProfile.php` with development dependencies installed. This compares 31 timed page loads for each mode with SQLite in memory, 50,000 rows, an unindexed filter and a warm Symfony ArrayAdapter. Measure again with your database, indexes and cache backend.

### Elasticsearch in one search

The application supplies a callback returning an associative array or, with `raw_json` enabled, a JSON string.
The bundle does not install a client or issue a separate count request.
The result is iterable and its `page` property retains search metadata, including
aggregations. Directly serializing that whole page could expose private fields.

~~~php
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;

// $params contains an authorized query. The adapter will append product_id.
$params['body']['sort'] = [['created_at' => 'desc']];
$search = new ElasticsearchSearch(
    $params,
    static fn (array $request): array => $client->search($request)->asArray(),
);
$page = $factory->create(CursorType::class, ['limit' => 50, 'max_limit' => 100]);
$result = $paging->paginate($search, $page, [
    'elasticsearch' => [
        'enabled' => true, 'track_total_hits' => false,
        'backward' => true, 'tie_breaker' => 'product_id', 'pit' => false,
    ],
]);
$next = $page->getNextCursor();
$previous = $page->getPreviousCursor();
$facets = $result->page['aggregations'] ?? [];

// Optional ViewBundle 8.2.4+ projection of the visible hits.
return $projection->elasticsearchResponse($result->viewSource(), $paths);
~~~

- Set `['elasticsearch' => false]` to reject search on this call. Pass `true` to enable search with the remaining defaults. Individual settings can override the application configuration, including `max_result_window`. The default window is 10,000. Match the index setting. Requests beyond it fail before the callback.
- Numbered pages use `from` and `size`. Cursors fetch one extra hit and use the full `sort` tuple of the last visible hit for `search_after`. With `backward: true` the previous link uses `before:` and the first visible tuple. The adapter reverses the sort, fetches the page and restores display order. Use field sorts for this mode. Script, geo-distance and `_doc` sorts cannot be reversed.
- Use a unique, non-null field with doc values across the whole result set. The bundle appends `tie_breaker` ascending if absent. Set it to `null` to disable automatic insertion on one call. A duplicate tuple at the page boundary raises an exception. This check cannot prove global uniqueness.
- Keep the query, sort, page size, access scope and snapshot stable across calls. URL-encode cursors. They contain readable values and grant no permissions. Recheck authorization on every request.
- Automatic tracking requests exact totals for `RangeType`, `ExtendedPaginationType` and `ExtendedCursorType`. Basic and cursor pages default to `track_total_hits: false`. Use `true` for an exact total or override with `null` to restore automatic selection. Disabling tracking for an extended page raises an exception. Timeouts, failed shards, malformed hits, early termination and lower bounds for exact totals are rejected.

### Elasticsearch snapshots across HTTP requests

For a changing index, enable a [point in time](https://www.elastic.co/docs/reference/elasticsearch/rest-apis/paginate-search-results).
Pass a dedicated `PointInTime` to `ElasticsearchSearch`. The following example uses
application callbacks to open and close the snapshot. `$savedId` is null on
the first page. On continuation, restore it from trusted server-side storage
scoped to this user, query, authorization context and navigation session.

~~~php
use ChamberOrchestra\PaginationBundle\Elasticsearch\ElasticsearchSearch;
use ChamberOrchestra\PaginationBundle\Elasticsearch\PointInTime;

$pit = new PointInTime(
    static fn (array $request): string => $client->openPointInTime($request)->asArray()['id'],
    static function (string $id) use ($client): void {
        $client->closePointInTime(['body' => ['id' => $id]]);
    },
    $savedId,
    $savedTotal ?? null,
);
$search = new ElasticsearchSearch(
    ['index' => 'products', 'body' => ['query' => $authorizedQuery, 'sort' => [['rank' => 'desc']]]],
    static fn (array $request): array => $client->search($request)->asArray(),
    $pit,
);
$result = $paging->paginate($search, $page, [
    'elasticsearch' => [
        'enabled' => true, 'backward' => true, 'tie_breaker' => null,
        'pit' => true, 'pit_keep_alive' => '2m', 'pit_cache_total' => true,
    ],
]);
// Save both together in trusted server-side storage, or clear it when the ID is null.
$latestId = $pit->id();
$latestTotal = $pit->cachedTotal();
~~~

The adapter opens the PIT on the first cursor page, uses the latest returned
`pit_id` and includes `_shard_doc` for deterministic ordering. A continuation
without its snapshot fails. Restart from page one if the PIT expires. Keep
identifiers out of public cursors, logs and projected metadata. Search failure
or a page with no navigation links triggers a close. Backward navigation may
keep the last page linked. Call `$pit->close()` when the user finishes or in
`finally` after a batch traversal. An abandoned snapshot expires after the TTL.
Manual `body.pit` is also supported with `pit: false`. The application then owns
renewal and cleanup. Numbered pages never open a managed PIT.

For `ExtendedCursorType`, `pit_cache_total: true` requests an exact count on the
first page. With automatic `track_total_hits` the same query and snapshot then
reuse it in both directions. The bundle sets `track_total_hits: false` internally
and restores the exact count on `$page` and `$result->page`. A changed query
triggers a fresh count. An unrelated snapshot cannot restore the saved count.
Use a fixed timestamp instead of relative date math such as `now`. For a live
recount use `pit_cache_total: false` or explicitly set `track_total_hits: true`.

### Raw Elasticsearch pages and ViewBundle

~~~php
$search = new ElasticsearchSearch(
    ['index' => 'products', 'body' => ['query' => $authorizedQuery, 'sort' => ['product_id']]],
    static fn (array $request): string => $client->search($request)->asString(),
);
$result = $paging->paginate($search, $page, [
    'elasticsearch' => [
        'enabled' => true, 'raw_json' => true, 'source_fields' => ['product_id', 'title'],
        'pit' => false, 'tie_breaker' => null,
    ],
]);
return $projection->elasticsearchResponse($result->viewSource(), $paths);
~~~

Use [ViewBundle 8.2.4+](https://github.com/chamber-orchestra/view-bundle/blob/v8.2.4/README.md#elasticsearch-search-pages)
and optional `chamger_orchestra_view` 0.5.0+ for native indexing. The adapter
validates metadata and reads boundary hits before passing visible rows to
ViewBundle. Without the native path it falls back to PHP decoding. Accessing
`$result->page` or iterating materializes the hits. Call `viewSource()` first for
projection. It is internal search input and may contain the PIT ID or private
metadata. Only return allowlisted fields to the client. `source_fields` narrows
the transfer and rejects conflicts with existing source filters. Pass `[]` to
leave the caller's source settings untouched.

### Forward-only exports

Use a dedicated `PointInTime` for the export. The `scan` option requires a
basic `CursorType` and a request without an explicit sort. It opens a managed
snapshot and selects `_shard_doc` order without totals or backward links.
Disable scan on endpoints requiring business order.

~~~php
$search = new ElasticsearchSearch(
    ['index' => 'products', 'body' => ['query' => $authorizedQuery]],
    static fn (array $request): array => $client->search($request)->asArray(),
    $pit,
);
try {
    $cursor = null;
    do {
        $page = $factory->create(CursorType::class, ['limit' => 100, 'cursor' => $cursor]);
        $result = $paging->paginate($search, $page, [
            'elasticsearch' => ['enabled' => true, 'scan' => true, 'track_total_hits' => false],
        ]);
        foreach ($result as $hit) {
            $writeRow($hit);
        }
        $cursor = $page->getNextCursor();
    } while (null !== $cursor);
} finally {
    $pit->close();
}
~~~

## Usage

A Doctrine `Query` keeps its bound parameters and hints during pagination. The page window applies
to a clone, leaving the original limit and offset intact. For an empty result, the range view supplies
an empty `pages` list. Page totals use integer arithmetic even above the exact range of floating-point numbers.

### Array pagination

```php
use ChamberOrchestra\PaginationBundle\Paging;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;

final class BookController
{
    public function __construct(
        private Paging $paging,
        private PaginationFactory $paginationFactory,
    ) {
    }

    public function index(): array
    {
        $pagination = $this->paginationFactory->create('range', [
            'page' => 1,
            'limit' => 10,
            'extended' => true,
        ]);

        $items = ['a', 'b', 'c'];
        $result = $this->paging->paginate($items, $pagination);

        return [
            'data' => $result,
            'meta' => $pagination->createView()->vars,
        ];
    }
}
```

### Doctrine EntityRepository pagination

```php
use ChamberOrchestra\PaginationBundle\Paging;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use Doctrine\ORM\EntityRepository;

public function list(EntityRepository $repository, Paging $paging, PaginationFactory $factory): array
{
    $pagination = $factory->create('range', [
        'page' => 1,
        'limit' => 20,
        'extended' => true,
    ]);

    $items = $paging->paginate($repository, $pagination, [
        'criteria' => ['status' => 'active'],
        'orderBy' => ['id' => 'ASC'],
    ]);

    return iterator_to_array($items);
}
```

### Doctrine Query/QueryBuilder pagination

```php
use ChamberOrchestra\PaginationBundle\Paging;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Book;

public function list(EntityManagerInterface $em, Paging $paging, PaginationFactory $factory): array
{
    $query = $em->createQueryBuilder()
        ->select('b')
        ->from(Book::class, 'b')
        ->orderBy('b.id', 'ASC')
        ->getQuery();

    $pagination = $factory->create('range', [
        'page' => 2,
        'limit' => 10,
        'extended' => true,
    ]);

    $items = $paging->paginate($query, $pagination);

    return iterator_to_array($items);
}
```

### Cursor-based pagination

For a single field, order by the unique `cursor_field` with an explicit
`ASC` or `DESC`. Use the sole identifier or a non-null unique column. A
single-column non-partial unique constraint also works. The next link is a
plain ID and the previous link is `before:<id>`. Reserve the `before:` prefix.
An empty SQL continuation keeps a link back. An empty first page clears both
links. The builder's filters, offsets and limits remain unchanged on the caller.

For numbered pagination, `page < 1` maps to page one. `max_page` defaults to
1,000,000. `max_offset` and `max_limit` are optional. Pages outside the configured
bounds raise `PageOutOfRangeException` (HTTP 404). Invalid limits raise
`InvalidOptionsException`.

#### Composite Doctrine cursors

~~~php
use ChamberOrchestra\PaginationBundle\Pagination\Type\ExtendedCursorType;

$qb->orderBy('p.createdAt', 'DESC')->addOrderBy('p.id', 'DESC');
$page = $factory->create(ExtendedCursorType::class, ['limit' => 50]);
$rows = $paging->paginate($qb, $page, [
    'sql_cursor' => ['composite' => true, 'distinct_joins' => 'auto', 'bound' => true],
    'count_cache' => ['enabled' => true, 'key' => $authorizedScopeKey, 'ttl' => 30],
]);
$meta = $page->createView()->vars;
~~~

- Use 2–16 distinct, non-null, mapped root fields with explicit directions. Mixed directions work. End with a unique column such as `id`. Avoid enum properties, computed expressions and fields from joined tables. The bundle reads edge values from Doctrine metadata. No custom getter is needed. Index the filter and ordering columns for your workload.
- Forward links carry a JSON tuple. Backward links prefix it with `before:`. URL-encode the complete token. Use public sort values and reapply authorization filters on every request. Use the same order and filters for both directions.
- `distinct_joins: auto` uses one page query for mapped to-one chains. Collection joins and unknown joins retain the distinct-ID pass. Use `true` to force that pass on all joined queries. Set `distinct_joins` to `false` only if the join produces at most one row per root. Otherwise SQL limits can truncate the page.
- `bound: true` adds an inclusive bound on the first field before the full keyset comparison. Index the ordering columns and inspect your query plan on deep pages. Override with `false` to compare plans. Standard datetime cursors retain nonzero microseconds. The database and write path must also preserve the requested precision. Restart older cursors that already lost the fraction.
- `CursorType` skips the count. `ExtendedCursorType` counts all matching roots before the cursor predicate. Its view includes `elementsCount` and `pagesCount`. A cached count requires a trusted scope key as described above. Rows remain live.

#### Single-field Doctrine cursors

```php
use ChamberOrchestra\PaginationBundle\Paging;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Book;

public function list(
    Request $request,
    EntityManagerInterface $em,
    Paging $paging,
    PaginationFactory $factory,
): array {
    $pagination = $factory->create(CursorType::class, [
        'cursor' => $request->query->get('cursor'),
        'limit' => 20,
    ]);

    $qb = $em->createQueryBuilder()
        ->select('b')
        ->from(Book::class, 'b')
        ->orderBy('b.id', 'ASC');

    $result = $paging->paginate($qb, $pagination, [
        'cursor_field' => 'b.id',
        'cursor_getter' => static fn (Book $book): mixed => $book->getId(),
    ]);

    return [
        'data' => $result,
        'meta' => $pagination->createView()->vars,
        // {
        //   "cursor": "42",
        //   "limit": 20,
        //   "next": "62",
        //   "previous": "before:43"
        // }
    ];
}
```

**Auto-resolved cursor fields (ULID entities)** — for entities with a ULID primary key, `cursor_field` and `cursor_getter` are auto-resolved from Doctrine metadata. No options needed:

```php
// Entity with #[ORM\Column(type: 'ulid')] identifier — just pass the QueryBuilder
$result = $paging->paginate($qb, $pagination);
```

This is handled by `CursorFieldPaging`, a decorator around `Paging` that is automatically registered when `doctrine/orm` is available. It inspects the QueryBuilder's root entity metadata and resolves the ULID identifier field and getter.

**Reading cursor from request automatically** — when the `cursor` option is omitted, `CursorType` reads it from the `cursor` request query parameter:

```php
// GET /books?cursor=42
$pagination = $factory->create(CursorType::class, [
    'limit' => 20,
    // 'cursor' is read from ?cursor= automatically
]);
```

**Cursor presence indicates page availability** — `getNextCursor()` returns null when there is no next page, and a cursor string when there is. Same for `getPreviousCursor()`.

### Twig rendering (optional)

```twig
{{ render_pagination(pagination_view) }}
```

Default templates are in `src/Resources/views/` and can be overridden in your application.

## Pagination types

| Type | Description | View vars |
|---|---|---|
| `pagination` | Basic next/previous navigation | `current`, `startPage`, `previous`, `next` |
| `range` | Numbered page links with configurable range | `current`, `pagesCount`, `elementsCount`, `startPage`, `endPage`, `previous`, `next`, `pages`, `pageParameter`, `limit` |
| `ExtendedPaginationType` | Next/previous with total counts | `current`, `previous`, `next`, `pagesCount`, `elementsCount` |
| `CursorType` | Cursor-based (keyset) pagination | `cursor`, `limit`, `next`, `previous` |
| `ExtendedCursorType` | Cursor navigation with totals | `cursor`, `limit`, `next`, `previous`, `elementsCount`, `pagesCount` |

The `pagination`, `range`, and `ExtendedPaginationType` types accept `page`, `limit` (default 12), `page_parameter`, and `extended` options. The `range` type additionally accepts `page_range` (default 8).

Both cursor types accept `cursor` (optional string) and `limit` (default 12). Use a sorted Doctrine query builder or an enabled `ElasticsearchSearch`.

Cursor pagination returns a list in display order even when the builder uses `INDEX BY`. Use a side-effect-free `cursor_getter`. It runs only for the edges needed to build links and can run once for a single row shared by both links.

## Development

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan (level max)
composer cs-check    # PHP-CS-Fixer (dry-run)
```

## License

MIT
