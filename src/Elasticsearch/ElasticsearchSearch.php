<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** The caller owns the client, authorization filters and optional PIT lifecycle. */
final readonly class ElasticsearchSearch
{
    /**
     * @param array<string, mixed>                              $params
     * @param \Closure(array<string,mixed>):array<string,mixed> $search
     */
    public function __construct(public array $params, public \Closure $search)
    {
    }
}
