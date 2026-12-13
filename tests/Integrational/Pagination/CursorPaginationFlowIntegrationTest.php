<?php

declare(strict_types=1);

namespace Tests\Integrational\Pagination;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\Ranked;

final class CursorPaginationFlowIntegrationTest extends KernelTestCase
{
    public function testFactoryCreatesCursorPagination(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $factory = $container->get(PaginationFactory::class);
        $pagination = $factory->create(CursorType::class, [
            'cursor' => '01JABC',
            'limit' => 20,
        ]);

        $this->assertInstanceOf(PaginationInterface::class, $pagination);
        $this->assertInstanceOf(CursorPaginationInterface::class, $pagination);
        $this->assertSame('01JABC', $pagination->getPosition());
        $this->assertSame(20, $pagination->getLimit());
    }

    public function testCursorPaginationCreatesView(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $factory = $container->get(PaginationFactory::class);
        $pagination = $factory->create(CursorType::class, [
            'cursor' => '01JABC',
            'limit' => 15,
        ]);

        $pagination->setNextCursor('01JNEXT');
        $pagination->setPreviousCursor('01JPREV');

        $view = $pagination->createView();

        $this->assertInstanceOf(PaginationView::class, $view);
        $this->assertSame('01JABC', $view->vars['cursor']);
        $this->assertSame(15, $view->vars['limit']);
        $this->assertSame('01JNEXT', $view->vars['next']);
        $this->assertSame('01JPREV', $view->vars['previous']);
    }

    public function testCursorPaginationWithNoOptions(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $factory = $container->get(PaginationFactory::class);
        $pagination = $factory->create(CursorType::class, []);

        $this->assertInstanceOf(CursorPaginationInterface::class, $pagination);
        $this->assertNull($pagination->getPosition());
        $this->assertSame(12, $pagination->getLimit());
    }

    /**
     * @return list<int>
     */
    private function pageCodes(QueryBuilder $qb, string $field, ?string $cursor, ?string &$next = null, ?string &$prev = null): array
    {
        $pagination = self::getContainer()->get(PaginationFactory::class)->create(CursorType::class, ['cursor' => $cursor, 'limit' => 2]);
        $rows = (new CursorQueryPaginator())->paginate($qb, $pagination, [
            'cursor_field' => $field,
            'cursor_getter' => static fn (Ranked $r): mixed => 'r.code' === $field ? $r->getCode() : $r->getRank(),
        ]);
        $next = $pagination->getNextCursor();
        $prev = $pagination->getPreviousCursor();

        return \array_map(static fn (Ranked $r): int => $r->getCode(), $rows);
    }

    private function rankedQb(string $order): QueryBuilder
    {
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        // duplicate ranks, unique codes
        foreach ([[1, 50], [1, 10], [1, 40], [2, 30], [2, 20]] as [$rank, $code]) {
            $em->persist(new Ranked($rank, $code));
        }
        $em->flush();

        return $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy('r.code', $order);
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function orders(): iterable
    {
        yield 'asc' => ['ASC', [10, 20, 30, 40, 50]];
        yield 'desc' => ['DESC', [50, 40, 30, 20, 10]];
    }

    /**
     * @param list<int> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orders')]
    public function testWalkThroughFactoryPaginationVisitsEveryRowOnceAndBack(string $order, array $expected): void
    {
        self::bootKernel();
        $qb = $this->rankedQb($order);

        $seen = [];
        $cursor = null;
        $prev = null;
        do {
            $seen = [...$seen, ...$this->pageCodes($qb, 'r.code', $cursor, $next, $prev)];
            $cursor = $next;
        } while (null !== $cursor);
        $this->assertSame($expected, $seen);

        $back = \array_slice($seen, 4);
        while (null !== $prev) {
            $back = [...$this->pageCodes($qb, 'r.code', $prev, $next, $prev), ...$back];
        }
        $this->assertSame($expected, $back);
    }

    public function testNonUniqueOrMissingOrderIsRejectedEarly(): void
    {
        self::bootKernel();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        $from = static fn () => $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r');

        foreach ([
            $from()->orderBy('r.rank', 'ASC'),
            $from()->orderBy('r.rank', 'ASC')->addOrderBy('r.id', 'ASC'),
            $from(),
        ] as $qb) {
            try {
                $this->pageCodes($qb, 'r.rank', null);
                $this->fail('unsupported cursor query was accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAColumnThatIsUniqueByATableConstraintIsAccepted(): void
    {
        self::bootKernel();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);

        $this->assertSame([], $this->pageCodes($em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy('r.slug', 'ASC'), 'r.slug', null));
    }
}
