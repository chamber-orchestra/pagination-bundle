<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** The caller owns the client, authorization filters and optional PIT callbacks. */
final readonly class ElasticsearchSearch
{
    /**
     * @param array<string, mixed>                                       $params
     * @param \Closure(array<string,mixed>):(array<string,mixed>|string) $search
     */
    public function __construct(public array $params, public \Closure $search, public ?PointInTime $pointInTime = null)
    {
    }
}
