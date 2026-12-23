<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

final class CursorTimestamp
{
    public static function encode(\DateTimeInterface $value, string $type, AbstractPlatform $platform): mixed
    {
        $text = Type::getType($type)->convertToDatabaseValue($value, $platform);
        if ('000000' !== $value->format('u') && self::supported($type) && \is_string($text)) {
            return \preg_replace('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?![.\d])/', '$1.'.$value->format('u'), $text);
        }

        return $text;
    }

    /** Bind fractional timestamps as strings so DBAL does not drop the fraction a second time. */
    public static function fractional(string $type, mixed $value, AbstractPlatform $platform): bool
    {
        if (!self::supported($type) || !\is_string($value) || !\str_contains($value, '.')) {
            return false;
        }
        if (!\preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}(?:[+-]\d{2}:?\d{2})?$/D', $value)) {
            throw new InvalidArgumentException('Invalid timestamp cursor.');
        }
        try {
            $date = Type::getType($type)->convertToPHPValue($value, $platform);
        } catch (\Doctrine\DBAL\Types\ConversionException $error) {
            throw new InvalidArgumentException('Invalid timestamp cursor.', previous: $error);
        }
        if (!$date instanceof \DateTimeInterface || self::encode($date, $type, $platform) !== $value) {
            throw new InvalidArgumentException('Invalid timestamp cursor.');
        }

        return true;
    }

    private static function supported(string $type): bool
    {
        return \in_array($type, ['datetime', 'datetime_immutable', 'datetimetz', 'datetimetz_immutable', 'datetime_utc', 'datetime_utc_immutable'], true);
    }
}
