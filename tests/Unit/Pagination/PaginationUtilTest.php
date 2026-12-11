<?php

declare(strict_types=1);

namespace Tests\Unit\Pagination;

use ChamberOrchestra\PaginationBundle\Exception\LogicException;
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationUtil;
use PHPUnit\Framework\TestCase;

final class PaginationUtilTest extends TestCase
{
    public function testGetOffsetUsesPageAndLimit(): void
    {
        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn(3);
        $pagination->method('getLimit')->willReturn(5);

        $this->assertSame(10, PaginationUtil::getOffset($pagination));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hugePositions')]
    public function testGetOffsetRejectsOverflowWithoutTypeError(int $position, int $limit): void
    {
        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn($position);
        $pagination->method('getLimit')->willReturn($limit);

        $this->expectException(\ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException::class);
        PaginationUtil::getOffset($pagination);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function hugePositions(): iterable
    {
        yield 'max' => [\PHP_INT_MAX, 12];
        yield 'big limit' => [\PHP_INT_MAX >> 1, 1000];
    }

    public function testGetOffsetClampsNonPositivePageToFirst(): void
    {
        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn(\PHP_INT_MIN);
        $pagination->method('getLimit')->willReturn(5);

        $this->assertSame(0, PaginationUtil::getOffset($pagination));
    }

    public function testGetPagesCountRequiresExtendedPagination(): void
    {
        $pagination = $this->createStub(PaginationInterface::class);

        $this->expectException(LogicException::class);
        PaginationUtil::getPagesCount($pagination);
    }

    public function testGetPagesCountUsesElementsCount(): void
    {
        $pagination = new class implements ExtendedPaginationInterface {
            public function getName(): string
            {
                return 'range';
            }

            public function getPosition(): int|string|null
            {
                return 1;
            }

            public function getLimit(): int
            {
                return 3;
            }

            public function createView(): \ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView
            {
                return new \ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView();
            }

            public function getElementsCount(): int
            {
                return 8;
            }

            public function setElementsCount(int $elementsCount): void
            {
            }
        };

        $this->assertSame(3, PaginationUtil::getPagesCount($pagination));
    }
}
