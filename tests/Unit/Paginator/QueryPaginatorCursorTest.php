<?php

declare(strict_types=1);

namespace Tests\Unit\Paginator;

use ChamberOrchestra\PaginationBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\PaginationBundle\Pagination\CursorPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator;
use Doctrine\ORM\Query\QueryException;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarExporter\ProxyHelper;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\Book;
use Tests\Fixtures\Entity\Ranked;

final class QueryPaginatorCursorTest extends TestCase
{
    private function skipIfLazyGhostUnavailable(): void
    {
        if (PHP_VERSION_ID < 80400 && (!\class_exists(ProxyHelper::class) || !\method_exists(ProxyHelper::class, 'generateLazyGhost'))) {
            $this->markTestSkipped('symfony/var-exporter is required for Doctrine lazy ghosts.');
        }
    }

    private function createCursorPagination(
        int $limit,
        ?string $cursor = null,
    ): CursorPaginationInterface {
        $pagination = $this->createStub(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn($limit);
        $pagination->method('getPosition')->willReturn($cursor);

        return $pagination;
    }

    public function testSupportsQueryBuilderWithCursorPagination(): void
    {
        $paginator = new CursorQueryPaginator();
        $qb = $this->createStub(QueryBuilder::class);
        $cursorPagination = $this->createStub(CursorPaginationInterface::class);
        $normalPagination = $this->createStub(PaginationInterface::class);

        $this->assertTrue($paginator->supports($qb, $cursorPagination));
        $this->assertFalse($paginator->supports($qb, $normalPagination));
        $this->assertFalse($paginator->supports($qb));
        $this->assertFalse($paginator->supports('nope', $cursorPagination));
    }

    public function testCursorKeepsExistingQueryParametersInBothDirections(): void
    {
        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'A', 'A', 'A', 'B']);
        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->where('b.title = :cursor')
            ->andWhere('b.id <= :cursor_1')
            ->setParameter('cursor', 'A')
            ->setParameter('cursor_1', 4)
            ->orderBy('b.id', 'ASC');

        $paginator = new CursorQueryPaginator();
        foreach (['1', 'before:4'] as $position) {
            $page = $this->createStub(CursorPaginationInterface::class);
            $page->method('getLimit')->willReturn(2);
            $page->method('getPosition')->willReturn($position);
            $results = $paginator->paginate($qb, $page, [
                'cursor_field' => 'b.id',
                'cursor_getter' => static fn (Book $book): string => (string) $book->getId(),
            ]);
            self::assertSame([2, 3], \array_map(static fn (Book $book): ?int => $book->getId(), $results));
            self::assertSame('A', $qb->getParameter('cursor')?->getValue());
            self::assertSame(4, $qb->getParameter('cursor_1')?->getValue());
            self::assertCount(2, $qb->getParameters());
        }
    }

    public function testCursorNeverSuppliesAnUnboundFilterValue(): void
    {
        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['a', '1', '1', 'b']);
        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->where('b.title = :cursor')
            ->orderBy('b.id', 'ASC');
        $page = $this->createStub(CursorPaginationInterface::class);
        $page->method('getLimit')->willReturn(2);
        $page->method('getPosition')->willReturn('1');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Too few parameters');
        (new CursorQueryPaginator())->paginate($qb, $page, [
            'cursor_field' => 'b.id',
            'cursor_getter' => static fn (Book $book): string => (string) $book->getId(),
        ]);
    }

    public function testFirstPage(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C', 'D', 'E']);

        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createMock(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn(3);
        $pagination->method('getPosition')->willReturn(null);

        // First page: no previous cursor, next cursor set (has more items)
        $pagination->expects($this->once())->method('setPreviousCursor')->with(null);
        $pagination->expects($this->once())->method('setNextCursor')->with($this->callback(static fn (mixed $v): bool => \is_string($v)));

        $paginator = new CursorQueryPaginator();
        $results = $paginator->paginate($qb, $pagination, ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b): mixed => $b->getId()]);

        $titles = \array_map(fn (Book $b) => $b->getTitle(), $results);
        $this->assertSame(['A', 'B', 'C'], $titles);
    }

    public function testPaginationWithCursor(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C', 'D', 'E']);

        $bookB = $em->getRepository(Book::class)->findOneBy(['title' => 'B']);
        $cursorId = (string) $bookB->getId();

        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createMock(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn(2);
        $pagination->method('getPosition')->willReturn($cursorId);

        // Middle page: both cursors set
        $pagination->expects($this->once())->method('setPreviousCursor')->with($this->callback(static fn (mixed $v): bool => \is_string($v)));
        $pagination->expects($this->once())->method('setNextCursor')->with($this->callback(static fn (mixed $v): bool => \is_string($v)));

        $paginator = new CursorQueryPaginator();
        $results = $paginator->paginate($qb, $pagination, ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b): mixed => $b->getId()]);

        $titles = \array_map(fn (Book $b) => $b->getTitle(), $results);
        $this->assertSame(['C', 'D'], $titles);
    }

    public function testDescOrderPagination(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C', 'D', 'E']);

        $bookD = $em->getRepository(Book::class)->findOneBy(['title' => 'D']);
        $cursorId = (string) $bookD->getId();

        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'DESC');

        $pagination = $this->createMock(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn(2);
        $pagination->method('getPosition')->willReturn($cursorId);

        // DESC with cursor: previous cursor set, next cursor set (has more)
        $pagination->expects($this->once())->method('setPreviousCursor')->with($this->callback(static fn (mixed $v): bool => \is_string($v)));
        $pagination->expects($this->once())->method('setNextCursor')->with($this->callback(static fn (mixed $v): bool => \is_string($v)));

        $paginator = new CursorQueryPaginator();
        $results = $paginator->paginate($qb, $pagination, ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b): mixed => $b->getId()]);

        $titles = \array_map(fn (Book $b) => $b->getTitle(), $results);
        $this->assertSame(['C', 'B'], $titles);
    }

    public function testLastPageHasNoNextCursor(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C']);

        $bookB = $em->getRepository(Book::class)->findOneBy(['title' => 'B']);
        $cursorId = (string) $bookB->getId();

        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createMock(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn(5);
        $pagination->method('getPosition')->willReturn($cursorId);

        // Last page: previous cursor set, next cursor null
        $pagination->expects($this->once())->method('setPreviousCursor')->with($this->callback(static fn (mixed $v): bool => \is_string($v)));
        $pagination->expects($this->once())->method('setNextCursor')->with(null);

        $paginator = new CursorQueryPaginator();
        $results = $paginator->paginate($qb, $pagination, ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b): mixed => $b->getId()]);

        $titles = \array_map(fn (Book $b) => $b->getTitle(), $results);
        $this->assertSame(['C'], $titles);
    }

    public function testEmptyResults(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();

        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createMock(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn(10);
        $pagination->method('getPosition')->willReturn(null);

        $pagination->expects($this->never())->method('setNextCursor');
        $pagination->expects($this->never())->method('setPreviousCursor');

        $paginator = new CursorQueryPaginator();
        $results = $paginator->paginate($qb, $pagination, ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b): mixed => $b->getId()]);

        $this->assertSame([], $results);
    }

    public function testThrowsWithoutCursorField(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createCursorPagination(10);

        $paginator = new CursorQueryPaginator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "cursor_field" option is required');
        $paginator->paginate($qb, $pagination, []);
    }

    public function testCustomCursorGetter(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B']);

        $qb = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createMock(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn(10);
        $pagination->method('getPosition')->willReturn(null);

        // No more items, so next cursor is null; no previous page, so previous cursor is null
        $pagination->expects($this->once())->method('setPreviousCursor')->with(null);
        $pagination->expects($this->once())->method('setNextCursor')->with(null);

        $paginator = new CursorQueryPaginator();
        $paginator->paginate($qb, $pagination, [
            'cursor_field' => 'b.id',
            'cursor_getter' => static fn (Book $b): string => $b->getTitle(),
        ]);
    }

    public function testDoesNotMutateQueryBuilderAndIgnoresSourceOffset(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C', 'D', 'E']);

        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', 'ASC')->setFirstResult(4);
        $dql = $qb->getDQL();
        $paginator = new CursorQueryPaginator();
        $options = ['cursor_field' => 'b.id', 'cursor_getter' => static fn (Book $b): mixed => $b->getId()];

        $first = $paginator->paginate($qb, $this->createCursorPagination(2, '1'), $options);
        $second = $paginator->paginate($qb, $this->createCursorPagination(2, '1'), $options);

        $this->assertSame(['B', 'C'], \array_map(static fn (Book $b) => $b->getTitle(), $first));
        $this->assertSame(['B', 'C'], \array_map(static fn (Book $b) => $b->getTitle(), $second));
        $this->assertSame($dql, $qb->getDQL());
        $this->assertCount(0, $qb->getParameters());
        $this->assertNull($qb->getMaxResults());
        $this->assertSame(4, $qb->getFirstResult());
    }

    /**
     * @return array{list<string>, ?string, ?string}
     */
    private function page(QueryBuilder $qb, int $limit, ?string $cursor, string $dir = 'b.id'): array
    {
        $next = $prev = null;
        $pagination = $this->createStub(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn($limit);
        $pagination->method('getPosition')->willReturn($cursor);
        $pagination->method('setNextCursor')->willReturnCallback(static function (?string $c) use (&$next): void {
            $next = $c;
        });
        $pagination->method('setPreviousCursor')->willReturnCallback(static function (?string $c) use (&$prev): void {
            $prev = $c;
        });
        $results = (new CursorQueryPaginator())->paginate($qb, $pagination, ['cursor_field' => $dir, 'cursor_getter' => static fn (Book $b): mixed => $b->getId()]);

        return [\array_map(static fn (Book $b) => $b->getTitle(), $results), $next, $prev];
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function directions(): iterable
    {
        yield 'asc' => ['ASC', ['A', 'B', 'C', 'D', 'E']];
        yield 'desc' => ['DESC', ['E', 'D', 'C', 'B', 'A']];
    }

    /**
     * @param list<string> $order
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directions')]
    public function testPreviousCursorRoundTrip(string $direction, array $order): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, $order === ['A', 'B', 'C', 'D', 'E'] ? $order : ['A', 'B', 'C', 'D', 'E']);
        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', $direction);
        $dql = $qb->getDQL();

        [$first, $next, $prev] = $this->page($qb, 2, null);
        $this->assertSame(\array_slice($order, 0, 2), $first);
        $this->assertNull($prev);

        [$second, $next2, $prev2] = $this->page($qb, 2, $next);
        $this->assertSame(\array_slice($order, 2, 2), $second);
        $this->assertNotNull($prev2);

        // previous from page 2 must return exactly page 1, in the original display order
        [$back, $next3, $prev3] = $this->page($qb, 2, $prev2);
        $this->assertSame($first, $back);
        $this->assertNull($prev3, 'no earlier page');
        $this->assertSame($next, $next3);

        // last page
        [$last, $nextLast] = $this->page($qb, 2, $next2);
        $this->assertSame([$order[4]], $last);
        $this->assertNull($nextLast);

        $this->assertSame($dql, $qb->getDQL());
        $this->assertCount(0, $qb->getParameters());
    }

    public function testEmptyResultKeepsCursorsNull(): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager();
        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', 'ASC');

        $this->assertSame([[], null, null], $this->page($qb, 2, null));
    }

    public function testRejectsCursorFieldThatIsNotLeadingSort(): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager();
        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.title', 'ASC')->addOrderBy('b.id', 'ASC');

        $this->expectException(InvalidArgumentException::class);
        $this->page($qb, 2, '1');
    }

    public function testHugeLimitDoesNotBecomeFloat(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C']);
        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', 'ASC');

        [$titles, $next] = $this->page($qb, \PHP_INT_MAX, null);

        $this->assertSame(['A', 'B', 'C'], $titles);
        $this->assertNull($next);
    }

    public function testEmptyForwardPageOffersWayBack(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C']);
        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', 'ASC');

        [$titles, $next, $prev] = $this->page($qb, 2, '99');

        $this->assertSame([], $titles);
        $this->assertNull($next);
        $this->assertSame('before:99', $prev);
    }

    public function testEmptyBackwardPageOffersWayForward(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C']);
        $qb = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', 'ASC');

        [$titles, $next, $prev] = $this->page($qb, 2, 'before:0');

        $this->assertSame([], $titles);
        $this->assertSame('0', $next);
        $this->assertNull($prev);
    }

    /**
     * @return array{list<int>, ?string, ?string} codes of the page, next cursor, previous cursor
     */
    private function codes(QueryBuilder $qb, int $limit, ?string $cursor, string $field = 'r.code'): array
    {
        $next = $prev = null;
        $pagination = $this->createStub(CursorPaginationInterface::class);
        $pagination->method('getLimit')->willReturn($limit);
        $pagination->method('getPosition')->willReturn($cursor);
        $pagination->method('setNextCursor')->willReturnCallback(static function (?string $c) use (&$next): void {
            $next = $c;
        });
        $pagination->method('setPreviousCursor')->willReturnCallback(static function (?string $c) use (&$prev): void {
            $prev = $c;
        });
        $getter = 'r.code' === $field ? static fn (Ranked $r): mixed => $r->getCode() : static fn (Ranked $r): mixed => $r->getRank();
        $results = (new CursorQueryPaginator())->paginate($qb, $pagination, ['cursor_field' => $field, 'cursor_getter' => $getter]);

        return [\array_map(static fn (Ranked $r) => $r->getCode(), $results), $next, $prev];
    }

    /**
     * Duplicate ranks, unique non-sequential codes.
     */
    private function rankedQb(string $dir): QueryBuilder
    {
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        foreach ([[1, 50], [1, 10], [1, 40], [2, 30], [2, 20], [3, 60], [3, 70]] as [$rank, $code]) {
            $em->persist(new Ranked($rank, $code));
        }
        $em->flush();

        return $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy('r.code', $dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dirs(): iterable
    {
        yield 'asc' => ['ASC'];
        yield 'desc' => ['DESC'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dirs')]
    public function testFullWalkForwardAndBackNoGapsNoDuplicates(string $dir): void
    {
        $this->skipIfLazyGhostUnavailable();
        $qb = $this->rankedQb($dir);
        $expected = [10, 20, 30, 40, 50, 60, 70];
        'DESC' === $dir && $expected = \array_reverse($expected);

        $seen = [];
        $pages = [];
        $cursor = null;
        do {
            [$codes, $next, $prev] = $this->codes($qb, 3, $cursor);
            $pages[] = [$codes, $prev];
            $seen = [...$seen, ...$codes];
            $cursor = $next;
        } while (null !== $cursor);
        $this->assertSame($expected, $seen);

        // walk back from the last page via previous cursors
        $back = $pages[\count($pages) - 1][0];
        $prev = $pages[\count($pages) - 1][1];
        while (null !== $prev) {
            [$codes, , $prev] = $this->codes($qb, 3, $prev);
            $back = [...$codes, ...$back];
        }
        $this->assertSame($expected, $back);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dirs')]
    public function testDeletedCursorRowStillContinuesWithoutGaps(string $dir): void
    {
        $this->skipIfLazyGhostUnavailable();
        $qb = $this->rankedQb($dir);
        [$first, $next] = $this->codes($qb, 3, null);
        $em = $qb->getEntityManager();
        $em->createQuery('DELETE '.Ranked::class.' r WHERE r.code = :c')->setParameter('c', (int) $next)->execute();

        [$second] = $this->codes($qb, 3, $next);
        $this->assertSame('ASC' === $dir ? [40, 50, 60] : [40, 30, 20], $second);
    }

    public function testRejectsNonUniqueCursorFieldEvenWhenSoleOrder(): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        $qb = $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy('r.rank', 'ASC');

        $this->expectException(InvalidArgumentException::class);
        $this->codes($qb, 2, null, 'r.rank');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeUniqueFields(): iterable
    {
        yield 'nullable one-column UniqueConstraint' => ['r.nick'];
        yield 'nullable unique column' => ['r.alias'];
        yield 'partial UniqueConstraint (where)' => ['r.label'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeUniqueFields')]
    public function testRejectsNullableOrPartialUniqueCursorField(string $field): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        $qb = $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy($field, 'ASC');

        $this->expectException(InvalidArgumentException::class);
        $this->codes($qb, 2, null, $field);
    }

    public function testRejectsTieBreakerThatIsNotTheCursor(): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        // ORDER BY rank, id with cursor "rank" used to skip every row sharing a rank
        $qb = $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy('r.rank', 'ASC')->addOrderBy('r.id', 'ASC');

        $this->expectException(InvalidArgumentException::class);
        $this->codes($qb, 2, null, 'r.rank');
    }

    public function testRejectsCursorFieldFollowedByExtraOrder(): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        $qb = $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r')->orderBy('r.code', 'ASC')->addOrderBy('r.id', 'ASC');

        $this->expectException(InvalidArgumentException::class);
        $this->codes($qb, 2, null);
    }

    public function testRejectsMissingOrderByBeforeAnyQuery(): void
    {
        $this->skipIfLazyGhostUnavailable();
        $em = DoctrineTestHelper::createEntityManager([Ranked::class]);
        $qb = $em->createQueryBuilder()->select('r')->from(Ranked::class, 'r');

        $this->expectException(InvalidArgumentException::class);
        $this->codes($qb, 2, null);
    }

    public function testIndexedResultsStayListsAndLowercaseDescendingReversesCorrectly(): void
    {
        $qb = $this->rankedQb('desc')->indexBy('r', 'r.code');
        self::assertSame([[70, 60], '60', null], $this->codes($qb, 2, null));
        self::assertSame([[50, 40], '40', 'before:50'], $this->codes($qb, 2, '60'));
        self::assertSame([[50, 40], '40', 'before:50'], $this->codes($qb, 2, 'before:30'));
    }

    public function testCursorGetterOnlyReadsEdgesNeededForLinks(): void
    {
        $qb = $this->rankedQb('ASC');
        foreach ([[10, null, []], [2, null, [20]], [2, '50', [60]], [1, '30', [40]], [2, 'before:30', [20]]] as [$limit, $cursor, $expected]) {
            $calls = [];
            (new CursorQueryPaginator())->paginate($qb, $this->createCursorPagination($limit, $cursor), [
                'cursor_field' => 'r.code',
                'cursor_getter' => static function (Ranked $row) use (&$calls): int {
                    return $calls[] = $row->getCode();
                },
            ]);
            self::assertSame($expected, $calls);
        }
    }
}
