<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\Pagination;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\PaginationBundle\Exception\LogicException;
use Doctrine\Common\Collections\Order;

class PaginationUtil
{
    private function __construct()
    {
    }

    /**
     * Normalizes ordering directions for Criteria::orderBy().
     *
     * doctrine/collections 3.x requires the Order enum where 2.x accepted plain
     * strings, so string directions are still accepted here and converted.
     *
     * @param array<string, string|Order>|null $orderings
     *
     * @return array<string, Order>
     */
    public static function normalizeOrderings(?array $orderings): array
    {
        return \array_map(
            static fn (string|Order $direction): Order => $direction instanceof Order
                ? $direction
                : Order::from(\strtoupper($direction)),
            $orderings ?? [],
        );
    }

    public static function getOffset(PaginationInterface $pagination): int
    {
        if ($pagination instanceof CursorPaginationInterface) {
            throw new LogicException('getOffset() is not applicable to cursor-based pagination.');
        }

        $position = $pagination->getPosition();
        if (!\is_int($position)) {
            throw new LogicException(\sprintf('getOffset() requires an integer position, got %s from pagination "%s".', \get_debug_type($position), $pagination->getName()));
        }

        $limit = $pagination->getLimit();
        // page < 1 is the first page; check before multiplying so the result never overflows into a float
        $skip = \max(1, $position) - 1;
        if ($limit > 0 && $skip > \intdiv(\PHP_INT_MAX, $limit)) {
            throw new InvalidArgumentException(\sprintf('Page %d with limit %d overflows the offset.', $position, $limit));
        }

        return $skip * $limit;
    }

    public static function getPagesCount(PaginationInterface $pagination): int
    {
        if (!$pagination instanceof ExtendedPaginationInterface) {
            throw new LogicException(\sprintf('Pagination of type %s should be marked as "extended" to use %s.', $pagination->getName(), __METHOD__));
        }

        $count = $pagination->getElementsCount();
        $limit = $pagination->getLimit();

        // Avoid rounding large counts to a float, or overflowing count + limit - 1.
        return \intdiv($count, $limit) + (int) ($count % $limit > 0);
    }
}
