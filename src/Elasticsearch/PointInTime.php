<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Elasticsearch;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;

/** One search session. Persist the latest ID in the application's trusted scope. */
final class PointInTime
{
    private ?string $binding = null;
    private string $session;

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
        $this->session = \bin2hex(\random_bytes(16));
        if (null !== $total && (null === $id || ($total['snapshot'] ?? null) !== \hash('sha256', $id) || !\is_string($total['key'] ?? null) || !\is_int($total['value'] ?? null) || $total['value'] < 0)) {
            throw new InvalidOptionsException('Invalid PIT count state.');
        }
        if ('' === $id) {
            throw new InvalidOptionsException('Empty PIT identifier.');
        }
    }

    /** @return array{id:string,binding:string,session:string,total:?array{key:string,value:int,snapshot:string}}|null */
    public function state(): ?array
    {
        if (null === $this->binding || null === $this->id) {
            return null;
        }

        return ['id' => $this->id, 'binding' => $this->binding, 'session' => $this->session, 'total' => $this->total];
    }

    /**
     * @param \Closure(array<string,mixed>):string                                                              $open
     * @param \Closure(string):void                                                                             $release
     * @param array{id:string,binding:string,session:string,total:?array{key:string,value:int,snapshot:string}} $state   trusted server-side state only
     */
    public static function restore(\Closure $open, \Closure $release, array $state): self
    {
        if (!isset($state['id'],$state['session'],$state['binding']) || !\is_string($state['id']) || !\is_string($state['binding']) || !\is_string($state['session']) || '' === $state['session']) {
            throw new InvalidOptionsException('Invalid stored PIT session.');
        }
        $pit = new self($open, $release, $state['id'], $state['total'] ?? null);
        $pit->session = $state['session'];
        $pit->binding = $state['binding'];

        return $pit;
    }

    public function session(): string
    {
        return $this->session;
    }

    public function id(): ?string
    {
        return $this->id;
    }

    /** @param array<string,mixed> $params */
    public function acquire(array $params, string $keepAlive, bool $continuation, string $binding): string
    {
        if (null !== $this->id && $this->binding !== $binding) {
            throw new InvalidOptionsException('PIT context changed. Restore the matching session or start a new search.');
        }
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
            $this->binding = $binding;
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
            $this->binding = null;
            $this->session = \bin2hex(\random_bytes(16));
        }
    }
}
