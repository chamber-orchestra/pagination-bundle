<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** Byte ranges come only from the native JSON validator. No substring search or regex parsing. */
final readonly class RawSearchPage
{
    /** @param list<int> $index */
    private function __construct(
        private string $json,
        private int $start,
        private int $length,
        private array $index,
    ) {
    }

    public static function index(string $json): ?self
    {
        if (!\extension_loaded('chamger_orchestra_view') || !\function_exists('chamger_orchestra_view_try_elasticsearch_json')) {
            return null;
        }
        // Ask the 0.5 API for a document index using a cheap, nullable metadata selector.
        /** @var array{string,int,int,3?:list<int>}|null $result */
        $result = \chamger_orchestra_view_try_elasticsearch_json($json, ['id' => '?string'], ['id' => ['_id']], true);

        return isset($result[3]) ? new self($json, $result[1], $result[2], $result[3]) : null;
    }

    public function count(): int
    {
        return \intdiv(\count($this->index), 2);
    }

    public function metadata(): mixed
    {
        return \json_decode(\substr_replace($this->json, '[]', $this->start, $this->length), true, 512, JSON_THROW_ON_ERROR);
    }

    public function sort(int $i): mixed
    {
        $hit = \json_decode($this->slice($i), true, 512, JSON_THROW_ON_ERROR);

        return \is_array($hit) ? ($hit['sort'] ?? null) : null;
    }

    public function visible(int $limit, bool $reverse): string
    {
        $count = $this->count();
        if (!$reverse && $count <= $limit) {
            return $this->json;
        }
        if (!$reverse) {
            $last = 2 * ($limit - 1);
            $end = $this->index[$last] + $this->index[$last + 1];

            return \substr_replace($this->json, ']', $end, $this->start + $this->length - $end);
        }
        $hits = [];
        for ($i = \min($limit, $count) - 1; $i >= 0; --$i) {
            $hits[] = $this->slice($i);
        }

        return \substr_replace($this->json, '['.\implode(',', $hits).']', $this->start, $this->length);
    }

    private function slice(int $i): string
    {
        return \substr($this->json, $this->index[2 * $i], $this->index[2 * $i + 1]);
    }
}
