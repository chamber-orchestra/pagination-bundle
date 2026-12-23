<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;

/** One search session. Persist the latest ID in the application's trusted scope. */
final class PointInTime
{
    /**
     * @param \Closure(array<string,mixed>):string $open
     * @param \Closure(string):void                $release
     */
    public function __construct(
        private readonly \Closure $open,
        private readonly \Closure $release,
        private ?string $id = null,
    ) {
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
    }

    public function close(): void
    {
        if (null !== $this->id) {
            ($this->release)($this->id);
            $this->id = null;
        }
    }
}
