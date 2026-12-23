<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;

/** One search session. Persist the latest ID in the application's trusted scope. */
final class PointInTime
{
    /**
     * @param \Closure(array<string,mixed>):string             $open
     * @param \Closure(string):void                            $release
     * @param array{key:string,value:int,snapshot:string}|null $total   only restore alongside its trusted PIT identifier
     */
    public function __construct(
        private readonly \Closure $open,
        private readonly \Closure $release,
        private ?string $id = null,
        private ?array $total = null,
    ) {
        if (null !== $total && (null === $id || ($total['snapshot'] ?? null) !== \hash('sha256', $id) || !\is_string($total['key'] ?? null) || !\is_int($total['value'] ?? null) || $total['value'] < 0)) {
            throw new InvalidOptionsException('Invalid PIT count state.');
        }
        if ('' === $id) {
            throw new InvalidOptionsException('Empty PIT identifier.');
        }
    }

    public function id(): ?string
    {
        return $this->id;
    }

    /** @param array<string,mixed> $params */
    public function acquire(array $params, string $keepAlive, bool $continuation): string
    {
        if (null === $this->id) {
            if ($continuation || !isset($params['index'])) {
                throw new InvalidOptionsException('A new PIT requires an index. Continuing a cursor requires its existing PIT.');
            }
            $request = ['index' => $params['index'], 'keep_alive' => $keepAlive];
            foreach (['routing', 'preference', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards'] as $key) {
                if (isset($params[$key])) {
                    $request[$key] = $params[$key];
                }
            }
            $this->renew(($this->open)($request));
        }

        return $this->id ?? throw new \UnexpectedValueException('Missing PIT identifier.');
    }

    public function renew(mixed $id): void
    {
        if (!\is_string($id) || '' === $id) {
            throw new \UnexpectedValueException('Expected a PIT identifier.');
        }
        $this->id = $id;
        if (null !== $this->total) {
            $this->total['snapshot'] = \hash('sha256', $id);
        }
    }

    /** @return array{key:string,value:int,snapshot:string}|null */
    public function cachedTotal(): ?array
    {
        return $this->total;
    }

    public function rememberTotal(string $key, int $value): void
    {
        if (null === $this->id || $value < 0) {
            throw new InvalidOptionsException('Expected an active snapshot and a non-negative total.');
        }
        $this->total = ['key' => $key, 'value' => $value, 'snapshot' => \hash('sha256', $this->id)];
    }

    public function close(): void
    {
        if (null !== $this->id) {
            ($this->release)($this->id);
            $this->id = null;
            $this->total = null;
        }
    }
}
