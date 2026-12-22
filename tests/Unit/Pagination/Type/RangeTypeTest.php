<?php

declare(strict_types=1);

namespace Tests\Unit\Pagination\Type;

use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class RangeTypeTest extends TestCase
{
    public function testEmptyCollectionDoesNotOfferPhantomPageLinks(): void
    {
        $view = $this->rangeView(0, 1, 20);

        self::assertSame([], $view->vars['pages']);
        self::assertSame(0, $view->vars['pagesCount']);
        self::assertNull($view->vars['previous']);
        self::assertNull($view->vars['next']);
    }

    public function testLastPageDoesNotOverflowOrLoseIntegerPrecision(): void
    {
        $view = $this->rangeView(\PHP_INT_MAX, \PHP_INT_MAX, 1);

        self::assertSame(\PHP_INT_MAX, $view->vars['pagesCount']);
        self::assertSame([\PHP_INT_MAX - 2, \PHP_INT_MAX - 1, \PHP_INT_MAX], $view->vars['pages']);
        self::assertSame(\PHP_INT_MAX, $view->vars['end']);
        self::assertNull($view->vars['next']);
    }

    private function rangeView(int $count, int $position, int $limit): PaginationView
    {
        $pagination = $this->createStub(ExtendedPaginationInterface::class);
        $pagination->method('getElementsCount')->willReturn($count);
        $pagination->method('getLimit')->willReturn($limit);
        $pagination->method('getPosition')->willReturn($position);
        $view = new PaginationView();
        (new RangeType(new RequestStack()))->buildView($view, $pagination, [
            'page_range' => 3, 'parameter' => 'page', 'limit' => $limit,
        ]);

        return $view;
    }

    public function testBuildViewCalculatesRanges(): void
    {
        $pagination = new class implements ExtendedPaginationInterface {
            public function getName(): string
            {
                return 'range';
            }

            public function getPosition(): int|string|null
            {
                return 3;
            }

            public function getLimit(): int
            {
                return 2;
            }

            public function createView(): PaginationView
            {
                return new PaginationView();
            }

            public function getElementsCount(): int
            {
                return 10;
            }

            public function setElementsCount(int $elementsCount): void
            {
            }
        };

        $type = new RangeType(new RequestStack());
        $view = new PaginationView();

        $type->buildView($view, $pagination, ['page_range' => 4, 'parameter' => 'page', 'limit' => 2]);

        $this->assertSame(3, $view->vars['current']);
        $this->assertSame(5, $view->vars['pagesCount']);
        $this->assertSame(10, $view->vars['elementsCount']);
        $pages = \array_map('intval', $view->vars['pages']);
        $this->assertSame([2, 3, 4, 5], $pages);
        $this->assertSame(2, $view->vars['previous']);
        $this->assertSame(4, $view->vars['next']);
    }
}
