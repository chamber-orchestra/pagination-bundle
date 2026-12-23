<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** @implements \IteratorAggregate<int,array<mixed>> */
final class ElasticsearchResult implements \IteratorAggregate
{
    /** @var array{hits:array{hits:list<array<mixed>>, ...}, ...} */
    private array $data;

    /** @var array{hits:array{hits:list<array<mixed>>, ...}, ...} */
    public array $page {
        get {
            if (null !== $this->json) {
                /** @var array{hits:array{hits:list<array<mixed>>}} $decoded */
                $decoded = \json_decode($this->json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                $this->data['hits']['hits'] = $decoded['hits']['hits'];
                $this->json = null;
            }

            return $this->data;
        }
    }

    /** @param array{hits:array{hits:list<array<mixed>>, ...}, ...} $page */
    public function __construct(array $page, private ?string $json = null, public readonly ?string $projectedJson = null)
    {
        $this->data = $page;
    }

    /** Input for ViewBundle's JsonRowProjection. Never return the unfiltered search payload publicly.
     * @return array<mixed>|string
     */
    public function viewSource(): array|string
    {
        return $this->json ?? $this->data;
    }

    public function getIterator(): \Traversable
    {
        yield from $this->page['hits']['hits'];
    }
}
