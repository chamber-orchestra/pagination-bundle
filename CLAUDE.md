# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

ChamberOrchestra Pagination Bundle is a Symfony bundle for paginating arrays, Doctrine ORM repositories, and Doctrine ORM queries. It features a type-based pagination factory with configurable options via Symfony OptionsResolver, built-in paginators for different data sources, cursor-based (keyset) pagination with automatic ULID cursor resolution, and Twig rendering helpers.

## Build and Test Commands

```bash
# Install dependencies
composer install

# Run all tests
composer test

# Run specific test file
vendor/bin/phpunit tests/Unit/Pagination/PaginationTest.php

# Run tests in specific directory
vendor/bin/phpunit tests/Unit/Paginator/

# Run single test method
vendor/bin/phpunit --filter testMethodName

# Static analysis (PHPStan at max level, src/ only)
composer analyse

# Code style check (dry-run)
composer cs-check

# Code style fix
vendor/bin/php-cs-fixer fix
```

## Architecture

### Pagination Factory

**PaginationFactory** (`src/Pagination/PaginationFactory.php`): Readonly class. Entry point for creating pagination objects. Looks up a `ResolvedPaginationType` from `PaginationRegistry`, calls `createBuilder()` to get a `PaginationConfigBuilder` with resolved options, then calls `buildPagination()` to populate the builder, and finally `getPagination()` to produce the concrete pagination object.

**PaginationRegistry** (`src/Pagination/PaginationRegistry.php`): Receives a `ServiceLocator` of `PaginationTypeInterface` services (tagged `pagination.type`). Wraps each in a `ResolvedPaginationType` on first access and caches the result.

**ResolvedPaginationType** (`src/Pagination/Type/Resolved/ResolvedPaginationType.php`): Wraps a `PaginationTypeInterface`. Lazily creates an `OptionsResolver`, delegates `configureOptions()` to the inner type once. `createBuilder()` resolves options through the resolver and returns a new `PaginationConfigBuilder`. Delegates `buildPagination()` and `buildView()` to the inner type.

### Pagination Types

**PaginationTypeInterface** (`src/Pagination/Type/PaginationTypeInterface.php`): Strategy interface with three methods: `configureOptions(OptionsResolver)` to define and validate options, `buildPagination(PaginationConfigBuilder, $options)` to populate the config builder, and `buildView(PaginationView, $pagination, $options)` to set view template variables.

**AbstractPaginationType** (`src/Pagination/Type/AbstractPaginationType.php`): Base class for page-based types. Configures common options: `page_parameter` (string, default `'page'`), `limit` (positive int, default 12), `page` (int|null, auto-read from request query if null), `extended` (bool, default false). The `page` normalizer reads from `RequestStack::getMainRequest()` when not explicitly provided. `buildPagination()` calls `setPosition()`, `setLimit()`, `setExtended()` on the builder. `buildView()` sets `pageParameter` and `limit` view vars.

**PaginationType** (`src/Pagination/Type/PaginationType.php`): Extends `AbstractPaginationType`. Basic next/prev navigation. View vars: `current`, `startPage`, `previous` (null if page 1), `next`.

**ExtendedPaginationType** (`src/Pagination/Type/ExtendedPaginationType.php`): Extends `AbstractPaginationType` with `extended` defaulting to true. View vars: `current`, `previous`, `next`, `pagesCount`, `elementsCount`.

**RangeType** (`src/Pagination/Type/RangeType.php`): Extends `AbstractPaginationType` with `extended` forced to true and `page_range` option (positive int, default 8). Calculates a sliding window of page numbers centered on the current page. View vars: `current`, `pagesCount`, `elementsCount`, `startPage`, `endPage`, `previous`, `next`, `pages` (array of page numbers), `pageParameter`, `limit`.

**CursorType** (`src/Pagination/Type/CursorType.php`): Standalone type (does not extend `AbstractPaginationType`). Options: `cursor` (string|null, auto-read from request query `cursor` param), `limit` (positive int, default 12). `buildPagination()` sets `setCursor(true)`, `setPosition(1)`, `setExtended(false)`. `buildView()` asserts `CursorPaginationInterface` and sets vars: `cursor`, `limit`, `next`, `previous` from `getNextCursor()`/`getPreviousCursor()`.

### Pagination Config Builder

**PaginationConfigBuilder** (`src/Pagination/PaginationConfigBuilder.php`): Mutable builder that collects `$position` (int), `$limit` (int), `$extended` (bool), and `$cursor` (bool) flags. `getPagination()` produces the concrete class: `CursorPagination` if cursor is true, `ExtendedPagination` if extended is true, otherwise `Pagination`. `getPaginationConfig()` returns a clone for immutable snapshots.

### Pagination Objects

**PaginationInterface** (`src/Pagination/PaginationInterface.php`): Contract with `getPosition(): int|string|null`, `getLimit(): int`, `getName(): string`, `createView(): PaginationView`.

**Pagination** (`src/Pagination/Pagination.php`): Base implementation. Delegates `getPosition()`, `getLimit()`, `getName()` to the stored `PaginationConfigBuilder`. `createView()` calls `ResolvedPaginationType::buildView()` via the config's type.

**ExtendedPaginationInterface** (`src/Pagination/ExtendedPaginationInterface.php`): Extends `PaginationInterface`, adds `getElementsCount(): int` and `setElementsCount(int): void`.

**ExtendedPagination** (`src/Pagination/ExtendedPagination.php`): Extends `Pagination`, implements `ExtendedPaginationInterface`. Stores a nullable `$elementsCount` set by the paginator during `Paging::paginate()`.

**CursorPaginationInterface** (`src/Pagination/CursorPaginationInterface.php`): Extends `PaginationInterface`, adds `setNextCursor(?string)`, `getNextCursor(): ?string`, `setPreviousCursor(?string)`, `getPreviousCursor(): ?string`.

**CursorPagination** (`src/Pagination/CursorPagination.php`): Extends `Pagination`, implements `CursorPaginationInterface`. Overrides `getPosition()` to return `options['cursor']` as `?string` instead of the builder's int position. Stores `$nextCursor` and `$previousCursor` set by `CursorQueryPaginator` during pagination.

**PaginationView** (`src/Pagination/View/PaginationView.php`): Simple data holder with a public `$vars` array populated by pagination types during `buildView()`.

### Pagination Utility

**PaginationUtil** (`src/Pagination/PaginationUtil.php`): Static utility. `getOffset()` computes `abs((int)position - 1) * limit`. `getPagesCount()` computes `ceil(elementsCount / limit)`, throws `LogicException` if pagination is not `ExtendedPaginationInterface`.

### Paging Layer

**PagingInterface** (`src/PagingInterface.php`): Contract with `paginate($target, PaginationInterface, $options): iterable`.

### Configurable count caching and Elasticsearch

See [usage examples](README.md#optional-count-cache-and-elasticsearch). Configure
`chamber_orchestra_pagination` in Symfony. Override individual nested settings in the
third argument of `PagingInterface::paginate()` for one call. Keep options server-side.
Never pass raw request arrays or store per-user settings on shared services.

- `sql_cursor.composite` defaults to false. With multiple ORDER BY entries, enable it for 2–16 distinct non-null root fields ending in a unique column. `CompositeOrder` builds typed lexicographic comparisons, including mixed directions. Preserve the `before:` prefix and encode the entire tuple in URLs. Keep single-field links compatible.
- ORM numbered pages and cursors share join detection. Keep `sql_cursor.collection_strategy: auto` for safe parent-first collection fetches. `parents_first` retains guards, `doctrine` opts out. Verify complete children, both directions and SQL precision after flush.
- For read-only DBAL rows see [ORM joins and DBAL projections](README.md#orm-joins-and-dbal-projections). Opt into `dbal.enabled`, use trusted named filters and a unique final key. Reapply authorization explicitly. Default to separate counts and measure before choosing `window`. Both SQL sections support `infer_total` and PostgreSQL-only positive `timeout_ms`.
- With raw JSON, pass a trusted ViewBundle `elasticsearchPlan()` as `projection`, consume `projectedJson` when available and fall back to `viewSource()`. Keep `single_pass` enabled with extension 0.6.0dev. Preserve unsigned sort integers with `asString()` or `JSON_BIGINT_AS_STRING`. Search `timeout_ms` and per-node `max_concurrent_shard_requests` default to zero (no override).
- `sql_cursor.distinct_joins` defaults to `auto`. Use direct hydration only for proven to-one paths. Unknown or collection joins use distinct root IDs. Force `true` for the legacy two-step path. Disable only for one-row-per-root queries. Clone the builder. Count the full filtered root set before adding cursor predicates for `ExtendedCursorType`. Basic cursors skip counts.
- `count_cache.enabled` and `elasticsearch.enabled` default to false. The count TTL defaults to 60 seconds. The search window defaults to 10,000. `track_total_hits` defaults to automatic exact totals for extended pages.
- Cache extended numbered and extended cursor Doctrine counts in `cache.app`. Set `['count_cache' => ['enabled' => true, 'key' => $scope, 'ttl' => 30]]`. The trusted key must cover dataset, tenant, access rights, all filters and revision. Omit page, cursor and limit. A missing key or `count_cache => false` bypasses caching. Fetch rows on every request.
- Wrap a trusted client callback in `Elasticsearch\ElasticsearchSearch`. Return a decoded search array or opt into raw JSON. The single search supplies the hits and any exact total. Select `CursorType` for `search_after` or `RangeType` for numbered pages. Keep the unique tie-breaker and any implicit PIT sort value. Preserve metadata when trimming the extra hit. Pass `$result->viewSource()` to `JsonRowProjection::elasticsearchResponse()` on ViewBundle 8.2.4+ with a reviewed field list.
- `elasticsearch.backward` defaults to false. Enable it to reverse field sort directions, preserve multi-value mode, invert missing placement and restore display order. Set `tie_breaker` to a unique doc-values field per index. Its default is null. Never trust a cursor for authorization.
- `elasticsearch.pit` defaults to false and `pit_keep_alive` to `1m`. For managed snapshots, pass `Elasticsearch\PointInTime` with open/close callbacks and a trusted per-call `pit_scope` (or `cursor_signing.scope`) for tenant, principal, permissions and navigation session. Persist the entire `state()` per session, restore via `PointInTime::restore()`, exclude it from public views, close after navigation and restart expired sessions. Use `_shard_doc` in both directions. Manual `body.pit` and managed PIT are mutually exclusive.
- `sql_cursor.bound` defaults to true. Retain the inclusive first-field index bound and full lexicographic predicate. Preserve six fractional digits for nonzero timestamps on both output and binding. Check forward and reverse navigation on PostgreSQL `timestamp(6)`.
- `cursor_signing` is opt-in. Configure a dedicated secret of at least 32 random bytes, a TTL (900 seconds) and `max_bytes` (16384). Always pass a trusted per-call `scope` including tenant, permissions, hidden filters and session. Reject invalid links before search. Do not expose configuration through query parameters. See [signed links](README.md#signed-links-for-doctrine-and-elasticsearch).
- `elasticsearch.pit_cache_total` reuses the first exact total for extended pages on a stable query and managed snapshot. Store state atomically in trusted storage and clear on close. Restart ID-only sessions and changed queries, indices or scopes. Use fixed timestamps in queries. Leave `track_total_hits` automatic to reuse counts.
- `elasticsearch.source_fields` restricts source transfer. With `raw_json: true` use `asString()` and `viewSource()` before iteration. The optional `chamger_orchestra_view` 0.5.0 index avoids full hit decoding. Never expose the raw payload. Preserve PHP fallback, partial-result rejection, reverse order and trimmed lookahead.
- `elasticsearch.scan` uses a managed PIT, `_shard_doc`, a basic cursor without explicit sort and no totals. Close in `finally` during exports. Keep scan, raw JSON, PIT count caching and signing off by default.
- Run `vendor/bin/phpunit --filter 'OptionalPaginationTest|CursorFeaturesTest|CursorOptimizationTest|ChamberOrchestraPaginationExtensionTest'` and the complete suite. Check tenant separation, TTL, zero results, one-call overrides, bounds, partial results, PIT and exact totals. Profile count caching with `benchmark/CountCacheProfile.php`.

**Paging** (`src/Paging.php`): Readonly class. Main orchestrator. Validates limit is set, asks `PaginatorRegistry` for a supporting paginator (throws `RuntimeException` if none found), resolves totals for extended numbered pages except Elasticsearch, then delegates to `paginator->paginate()`.

### Paginators

**PaginatorInterface** (`src/Paginator/PaginatorInterface.php`): Contract with `supports($target, ?$pagination): bool`, `count($target, $options): int`, `paginate($target, $pagination, $options): iterable`.

**AbstractPaginator** (`src/Paginator/AbstractPaginator.php`): Empty abstract base class implementing `PaginatorInterface`.

**PaginatorRegistry** (`src/Paginator/PaginatorRegistry.php`): Readonly class. Receives `iterable<PaginatorInterface>` (tagged `pagination.paginator`). `getSupportedPaginator()` iterates paginators and returns the first one where `supports()` returns true.

**ArrayPaginator** (`src/Paginator/ArrayPaginator.php`): Supports `array` and `ArrayObject`. Uses `array_slice()` with offset from `PaginationUtil::getOffset()`. Returns `ArrayObject` when input is `ArrayObject`, plain array otherwise.

**EntityRepositoryPaginator** (`src/Paginator/EntityRepositoryPaginator.php`): Supports `EntityRepository`. Accepts `criteria` (array or `Criteria`) and `orderBy` options. For `Criteria`: calls `matching()` then sets `firstResult`/`maxResults`/`orderBy` on the criteria. For arrays: delegates to `findBy()`.

**QueryPaginator** (`src/Paginator/QueryPaginator.php`): Supports `Query` and `QueryBuilder` (when `Doctrine\ORM\Tools\Pagination\Paginator` exists). Sets `firstResult`/`maxResults` on the query. Respects `HINT_FETCH_JOIN_COLLECTION` query hint to control join collection behavior. Wraps results in `Doctrine\ORM\Tools\Pagination\Paginator`.

**CursorQueryPaginator** (`src/Paginator/CursorQueryPaginator.php`): Supports `QueryBuilder` + `CursorPaginationInterface`. Single-field mode requires `cursor_field` and `cursor_getter` (Closure) in options. Applies cursor filter as a `WHERE` clause (using `>` or `<` depending on ASC/DESC order). Fetches `limit+1` results to detect next page existence. Drops the extra result and normalizes indexed rows into a list in display order. Read only the edges needed for the previous and next cursors. Test indexed results and lowercase descending order in both directions.

### Doctrine Cursor Integration

**CursorFieldPaging** (`src/Doctrine/Cursor/CursorFieldPaging.php`): Readonly class implementing `PagingInterface`. Decorator around `Paging`. When the target is a `QueryBuilder`, the pagination is `CursorPaginationInterface`, and neither a composite order nor an explicit `cursor_field` is selected, it auto-resolves cursor options via `CursorFieldResolver` and merges them into the options array. Otherwise delegates directly to inner `Paging`.

**CursorFieldResolver** (`src/Doctrine/Cursor/CursorFieldResolver.php`): Readonly class. Inspects a `QueryBuilder`'s root entity metadata. Validates the entity has a single identifier field of ULID type (throws `LogicException` otherwise). Returns `cursor_field` (aliased field name) and `cursor_getter` (closure reading field value via metadata).

### Twig Integration

**PaginationRuntime** (`src/Twig/PaginationRuntime.php`): Readonly Twig runtime extension. Delegates `render()` to `Processor`.

**Processor** (`src/Twig/Helper/Processor.php`): Renders a `PaginationView` using Twig's `Environment::render()`, merging `$view->vars` with optional `$viewOptions` via `array_replace_recursive`. Default template: `@ChamberOrchestraPagination/pagination/sliding.html.twig`.

### Repository Trait

**PaginationEntityRepositoryTrait** (`src/Repository/PaginationEntityRepositoryTrait.php`): Trait for Doctrine `EntityRepository`. Uses `PaginationAwareTrait` to inject `Paging`. Provides `list()` and `listBy()` methods that accept `PaginationInterface|int|null`. When given a `PaginationInterface`, delegates to `Paging::paginate()` with the repository as target. When given a `Criteria`, uses `matching()`. Otherwise falls back to `findBy()`.

### Helper Traits

**PaginationTrait** (`src/PaginationTrait.php`): For services with a `$container` property. Provides `createPagination($type, $options)` that fetches `PaginationFactory` from the container.

**PaginationAwareTrait** (`src/PaginationAwareTrait.php`): Stores a nullable `$paging` property with a `#[Required]` setter `withPaging()`.

### View Layer

**PaginatedView** (`src/View/PaginatedView.php`): Extends `DataView` from `chamber-orchestra/view-bundle`. Wraps paginated entries with pagination metadata extracted from `PaginationView::$vars`. Supports mapping via callable or class name. Used for API responses with pagination headers.

### Service Configuration

Services are autowired and autoconfigured via `src/Resources/config/services.php`. `PaginatorInterface` implementations are auto-tagged with `pagination.paginator`. `PaginationTypeInterface` implementations are auto-tagged with `pagination.type` (also via `ChamberOrchestraPaginationExtension::load()`). `PaginatorRegistry` receives paginators via `tagged_iterator`, `PaginationRegistry` receives types via `tagged_locator`. `PaginationFactory` is the only public service. `CursorFieldPaging` decorates `Paging` conditionally (only when `Doctrine\ORM\QueryBuilder` class exists).

## Testing

- **Unit tests**: `tests/Unit/` — mirror the `src/` structure, test individual classes in isolation with mocked dependencies
- **Integration tests**: `tests/Integrational/` — test bundle integration with Symfony and Doctrine
- **Test kernel**: `tests/Integrational/TestKernel.php` boots minimal Symfony with FrameworkBundle, TwigBundle, and ChamberOrchestraPaginationBundle
- **Fixtures**: `tests/Fixtures/Doctrine/DoctrineTestHelper.php` creates in-memory SQLite EntityManagers; `tests/Fixtures/Entity/` contains test entities (`Book` with auto-increment ID, `Article` with ULID)
- Doctrine tests may skip via `skipIfLazyGhostUnavailable()` on PHP < 8.4 without symfony/var-exporter

When writing tests, follow existing patterns: unit tests under `tests/Unit/` mirroring `src/` structure, integration tests under `tests/Integrational/` extending `KernelTestCase`.

## Code Style

- PHP 8.5+ with strict types (`declare(strict_types=1);`)
- PSR-4 autoloading: `ChamberOrchestra\PaginationBundle\` → `src/`, `Tests\` → `tests/`
- PER-CS 2.0 + Symfony ruleset enforced by php-cs-fixer
- Native function calls backslash-prefixed: `\count()`, `\array_map()`, `\sprintf()`
- No global namespace imports — use fully qualified or `use` statements
- Single quotes, short array syntax, alphabetical imports, trailing commas in multiline
- Readonly classes for immutable services and value objects

## Dependencies

- CI runs Twig 4 on PHP 8.5 and 8.6 and checks Twig 3 compatibility on PHP 8.5. Keep beta stability flags scoped to the Twig packages.
- Requires PHP 8.5, Symfony 8.2 components (`dependency-injection`, `config`, `framework-bundle`, `runtime`, `options-resolver`)
- Optional: `doctrine/orm` 3.6+ and `doctrine/doctrine-bundle` for Doctrine paginators, `twig/twig` 3.29+ or 4.x for Twig rendering, `chamber-orchestra/view-bundle` 8.0 for `PaginatedView`, `symfony/uid` for ULID cursor support
- Main branch is `main`

## Regression checks for 8.2.5

Run the cursor suite with SQLite and a dedicated PostgreSQL database using `PAGINATION_TEST_DB_URL` and the `pdo-pgsql://` scheme. The fixture recreates its schema. Check indexed results, backwards traversal, binary UID ordering and the partial unique index on active rows.
