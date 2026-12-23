<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

/** Byte ranges come only from the native JSON validator. No substring search or regex parsing. */
final readonly class RawSearchPage
{
    /** @param list<int> $index
     * @param array<int,?string> $sorts
     */
    private function __construct(
        private string $json,
        private int $start,
        private int $length,
        private array $index,
        private array $sorts = [],
        public ?string $projectedJson = null,
    ) {
    }

    /** @param array{array<string,string>,array<string,non-empty-list<non-empty-string>>}|null $plan */
    public static function index(string $json, int $limit, bool $reverse, ?array $plan, bool $singlePass): ?self
    {
        if (!\extension_loaded('chamger_orchestra_view') || !\function_exists('chamger_orchestra_view_try_elasticsearch_json')) {
            return null;
        }
        if ($singlePass && \function_exists('chamger_orchestra_view_try_elasticsearch_page')) {
            [$fields,$paths] = $plan ?? [['id' => '?string'], ['id' => ['_id']]];
            /** @var array{string,int,int,list<int>,?string,?string,?string}|null $native */
            $native = \chamger_orchestra_view_try_elasticsearch_page($json, $fields, $paths, $limit, $reverse);
            if (null !== $native) {
                [$projected,$start,$length,$index,$first,$last,$extra] = $native;
                $visible = \min($limit, \intdiv(\count($index), 2));
                $sorts = [0 => $first, $visible - 1 => $last, $visible => $extra];

                return new self($json, $start, $length, $index, $sorts, null !== $plan ? $projected : null);
            }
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
        return \json_decode(\substr_replace($this->json, '[]', $this->start, $this->length), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    public function sort(int $i): mixed
    {
        if (isset($this->sorts[$i])) {
            return \json_decode($this->sorts[$i], true, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        }
        $hit = \json_decode($this->slice($i), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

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
