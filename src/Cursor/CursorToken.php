<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Cursor;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;

/** Request-local codec. The application supplies the complete, trusted authorization/filter scope. */
final readonly class CursorToken
{
    private function __construct(
        #[\SensitiveParameter] private string $secret,
        private string $context,
        private int $ttl,
        private int $maxBytes,
    ) {
    }

    /** @param array<string,mixed> $defaults
     * @param \Closure():string $context
     */
    public static function forCall(#[\SensitiveParameter] array $defaults, #[\SensitiveParameter] mixed $options, \Closure $context): ?self
    {
        $base = ['enabled' => false, 'secret' => null, 'ttl' => 900, 'max_bytes' => 16384, 'scope' => null];
        if (\is_bool($options)) {
            $options = ['enabled' => $options];
        }
        if (!\is_array($options) || \array_diff_key($options, $base)) {
            throw new InvalidOptionsException('Invalid cursor signing settings.');
        }
        $options += $defaults + $base;
        if (false === $options['enabled']) {
            return null;
        }
        if (true !== $options['enabled'] || !\is_string($options['secret']) || \strlen($options['secret']) < 32
            || !\is_string($options['scope']) || '' === \trim($options['scope'])
            || !\is_int($options['ttl']) || $options['ttl'] < 1 || $options['ttl'] > 31536000
            || !\is_int($options['max_bytes']) || $options['max_bytes'] < 64 || $options['max_bytes'] > 65536) {
            throw new InvalidOptionsException('Signing requires a trusted scope, a secret of at least 32 bytes and valid limits.');
        }

        return new self($options['secret'], \hash('sha256', \json_encode(['pagination.v1', $options['scope'], $context(), $options['ttl']], JSON_THROW_ON_ERROR), true), $options['ttl'], $options['max_bytes']);
    }

    public function encode(string $cursor): string
    {
        $payload = (\time() + $this->ttl).'.'.$cursor;
        $token = self::base64url(\hash_hmac('sha256', $this->context.$payload, $this->secret, true).$payload);
        if (\strlen($token) > $this->maxBytes) {
            throw new InvalidOptionsException('Signed cursor exceeds the configured size.');
        }

        return $token;
    }

    public function decode(string $token, ?int $now = null): string
    {
        if (\strlen($token) <= $this->maxBytes) {
            $raw = \base64_decode(\strtr($token, '-_', '+/'), true);
            if (false !== $raw && \strlen($raw) > 32 && self::base64url($raw) === $token) {
                $payload = \substr($raw, 32);
                if (\hash_equals(\hash_hmac('sha256', $this->context.$payload, $this->secret, true), \substr($raw, 0, 32))) {
                    $parts = \explode('.', $payload, 2);
                    if (isset($parts[1]) && (int) $parts[0] > ($now ?? \time())) {
                        return $parts[1];
                    }
                }
            }
        }
        throw new InvalidOptionsException('Invalid or expired signed cursor.');
    }

    private static function base64url(string $raw): string
    {
        return \rtrim(\strtr(\base64_encode($raw), '+/', '-_'), '=');
    }
}
