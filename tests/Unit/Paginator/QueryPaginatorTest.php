<?php

declare(strict_types=1);

namespace Tests\Unit\Paginator;

use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Paginator\QueryPaginator;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarExporter\ProxyHelper;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\Book;

final class QueryPaginatorTest extends TestCase
{
    public function testSupportsQueryAndQueryBuilder(): void
    {
        $paginator = new QueryPaginator();

        $query = $this->createStub(Query::class);
        $builder = $this->createStub(QueryBuilder::class);

        $this->assertTrue($paginator->supports($query));
        $this->assertTrue($paginator->supports($builder));
        $this->assertFalse($paginator->supports('nope'));
    }

    public function testPaginateWithQueryBuilder(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $entityManager = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($entityManager, ['A', 'B', 'C', 'D']);

        $builder = $entityManager->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC');

        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn(2);
        $pagination->method('getLimit')->willReturn(2);

        $paginator = new QueryPaginator();

        $result = $paginator->paginate($builder, $pagination);

        $this->assertSame(['C', 'D'], \array_map(fn (Book $book) => $book->getTitle(), \iterator_to_array($result)));
    }

    public function testDirectQueryKeepsBoundFiltersAndHintsWithoutChangingItsWindow(): void
    {
        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'A', 'B']);
        $query = $em->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->where('b.title = :group')
            ->orderBy('b.id', 'ASC')
            ->setParameter('group', 'A')
            ->getQuery()
            ->setHint(QueryPaginator::HINT_FETCH_JOIN_COLLECTION, true)
            ->setHint(Query::HINT_READ_ONLY, true)
            ->setFirstResult(10)
            ->setMaxResults(20);

        $page = $this->createStub(PaginationInterface::class);
        $page->method('getPosition')->willReturn(2);
        $page->method('getLimit')->willReturn(1);
        $paginator = new class extends QueryPaginator {
            public bool $joins = false;

            protected function createPaginator(Query $query, bool $fetchJoinCollection): Paginator
            {
                $this->joins = $fetchJoinCollection;

                return parent::createPaginator($query, $fetchJoinCollection);
            }
        };

        $em->clear();
        $books = \iterator_to_array($paginator->paginate($query, $page));
        self::assertTrue($paginator->joins);
        self::assertCount(1, $books);
        self::assertSame(3, $books[0]->getId());
        self::assertTrue($em->getUnitOfWork()->isReadOnly($books[0]));
        self::assertSame(10, $query->getFirstResult());
        self::assertSame(20, $query->getMaxResults());
        self::assertSame('A', $query->getParameter('group')?->getValue());
    }

    public function testCountWithQuery(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $entityManager = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($entityManager, ['A', 'B', 'C']);

        $query = $entityManager->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->getQuery();

        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn(1);
        $pagination->method('getLimit')->willReturn(2);

        $paginator = new QueryPaginator();

        $this->assertSame(3, $paginator->count($query));

        $result = $paginator->paginate($query, $pagination);
        $this->assertCount(2, \iterator_to_array($result));
    }

    private function skipIfLazyGhostUnavailable(): void
    {
        if (PHP_VERSION_ID < 80400 && (!\class_exists(ProxyHelper::class) || !\method_exists(ProxyHelper::class, 'generateLazyGhost'))) {
            $this->markTestSkipped('symfony/var-exporter is required for Doctrine lazy ghosts.');
        }
    }

    public function testPaginateHonorsFetchJoinCollectionHint(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $entityManager = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($entityManager, ['A', 'B', 'C', 'D']);

        $query = $entityManager->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->orderBy('b.id', 'ASC')
            ->getQuery();

        $query->setHint(QueryPaginator::HINT_FETCH_JOIN_COLLECTION, false);

        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn(1);
        $pagination->method('getLimit')->willReturn(2);

        $paginator = new class extends QueryPaginator {
            public ?bool $fetchJoinCollection = null;

            protected function createPaginator(Query $query, bool $fetchJoinCollection): Paginator
            {
                $this->fetchJoinCollection = $fetchJoinCollection;

                return parent::createPaginator($query, $fetchJoinCollection);
            }
        };

        $paginator->paginate($query, $pagination);

        $this->assertFalse($paginator->fetchJoinCollection);
    }

    public function testCountHonorsFetchJoinCollectionHint(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $entityManager = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($entityManager, ['A', 'B', 'C']);

        $query = $entityManager->createQueryBuilder()
            ->select('b')
            ->from(Book::class, 'b')
            ->getQuery();

        $query->setHint(QueryPaginator::HINT_FETCH_JOIN_COLLECTION, true);

        $paginator = new class extends QueryPaginator {
            public ?bool $fetchJoinCollection = null;

            protected function createPaginator(Query $query, bool $fetchJoinCollection): Paginator
            {
                $this->fetchJoinCollection = $fetchJoinCollection;

                return parent::createPaginator($query, $fetchJoinCollection);
            }
        };

        $this->assertSame(3, $paginator->count($query));
        $this->assertTrue($paginator->fetchJoinCollection);
    }

    public function testPaginateDoesNotMutateGivenQuery(): void
    {
        $this->skipIfLazyGhostUnavailable();

        $em = DoctrineTestHelper::createEntityManager();
        DoctrineTestHelper::seedBooks($em, ['A', 'B', 'C', 'D']);

        $query = $em->createQueryBuilder()->select('b')->from(Book::class, 'b')->orderBy('b.id', 'ASC')->getQuery();

        $pagination = $this->createStub(PaginationInterface::class);
        $pagination->method('getPosition')->willReturn(2);
        $pagination->method('getLimit')->willReturn(2);

        (new QueryPaginator())->paginate($query, $pagination);

        $this->assertSame(0, $query->getFirstResult());
        $this->assertNull($query->getMaxResults());
        $this->assertSame(4, (new QueryPaginator())->count($query));
    }
}
