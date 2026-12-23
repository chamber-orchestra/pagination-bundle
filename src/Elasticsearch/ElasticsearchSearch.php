<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** The caller owns the client, authorization filters and optional PIT callbacks. */
final readonly class ElasticsearchSearch
{
    /**
     * @param array<string, mixed>                                                            $params
     * @param \Closure(array<string,mixed>):(array<string,mixed>|string)                      $search
     * @param array{array<string,string>,array<string,non-empty-list<non-empty-string>>}|null $projection trusted JsonRowProjection::elasticsearchPlan()
     */
    public function __construct(public array $params, public \Closure $search, public ?PointInTime $pointInTime = null, public ?array $projection = null)
    {
    }
}
