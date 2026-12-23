<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** @implements \IteratorAggregate<int,array<mixed>> */
final readonly class ElasticsearchResult implements \IteratorAggregate
{
    /** @param array{hits:array{hits:list<array<mixed>>, ...}, ...} $page */
    public function __construct(public array $page)
    {
    }

    public function getIterator(): \Traversable
    {
        yield from $this->page['hits']['hits'];
    }
}
