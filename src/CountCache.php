<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use Psr\Cache\CacheItemInterface;
use Symfony\Contracts\Cache\CacheInterface;

final readonly class CountCache
{
    public function __construct(private CacheInterface $pool, private bool $enabled = false, private int $ttl = 60)
    {
    }

    /** @param \Closure():int $count */
    public function resolve(mixed $options, \Closure $count, string $namespace = ''): int
    {
        if (\is_bool($options)) {
            $options = ['enabled' => $options];
        }
        if (!\is_array($options) || \array_diff_key($options, ['enabled' => true, 'ttl' => true, 'key' => true])) {
            throw new InvalidOptionsException('Invalid count_cache options.');
        }
        $options += ['enabled' => $this->enabled, 'ttl' => $this->ttl, 'key' => null];
        $ttl = $options['ttl'];
        $key = $options['key'];
        if (!\is_bool($options['enabled']) || !\is_int($ttl) || $ttl < 1 || (null !== $key && (!\is_string($key) || '' === \trim($key)))) {
            throw new InvalidOptionsException('Expected a boolean enabled, positive TTL and a non-empty count cache key.');
        }
        // No implicit global key. Only the caller knows the active authorization
        // scope, tenant, Doctrine filters and invalidation version.
        if (!$options['enabled'] || null === $key) {
            return $count();
        }

        return $this->pool->get(\hash('sha256', 'chamber.pagination.count.v1.'.$namespace."\0".$ttl.'.'.$key), static function (CacheItemInterface $item) use ($ttl, $count): int {
            $item->expiresAfter($ttl);

            return $count();
        });
    }
}
