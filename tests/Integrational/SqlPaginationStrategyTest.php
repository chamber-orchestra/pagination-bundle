<?php

declare(strict_types=1);

namespace Tests\Integrational;

use ChamberOrchestra\PaginationBundle\Doctrine\Cursor\CollectionPage;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\CursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\ExtendedCursorType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;
use ChamberOrchestra\PaginationBundle\Paginator\CursorQueryPaginator;
use ChamberOrchestra\PaginationBundle\Paginator\PaginatorRegistry;
use ChamberOrchestra\PaginationBundle\Paginator\QueryPaginator;
use ChamberOrchestra\PaginationBundle\Paging;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\CursorRecord;

final class SqlPaginationStrategyTest extends KernelTestCase
{
    private PaginationFactory $factory;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->factory = self::getContainer()->get(PaginationFactory::class);
    }

    private function builder(bool $managed = false): QueryBuilder
    {
        $em = DoctrineTestHelper::createEntityManager([CursorRecord::class]);
        foreach (\range(1, 5) as $id) {
            $time = new \DateTimeImmutable('2026-01-01 11:22:33.00000'.$id);
            $em->persist($root = new CursorRecord($id, $time));
            foreach (\range(1, 3) as $i) {
                $em->persist(new CursorRecord(10 * $id + $i, $time, $root));
            }
        }
        $em->flush();
        if (!$managed) {
            $em->clear();
        }

        return $em->getRepository(CursorRecord::class)->createQueryBuilder('r')
            ->where('r.parent IS NULL')->orderBy('r.id', 'ASC');
    }

    public function testNumberedCollectionPagesForQueryAndBuilder(): void
    {
        $qb = $this->builder()->leftJoin('r.children', 'c')->addSelect('c');
        $paging = new Paging(new PaginatorRegistry([new QueryPaginator()]));
        foreach ([$qb, $qb->getQuery()] as $target) {
            foreach ([[1, 2], [3, 4], [5]] as $page => $expected) {
                $qb->getEntityManager()->clear();
                $numbered = $this->factory->create(RangeType::class, ['limit' => 2, 'page' => $page + 1]);
                $rows = \iterator_to_array($paging->paginate($target, $numbered), false);
                self::assertSame(5, $numbered->getElementsCount());
                self::assertSame($expected, \array_column($rows, 'id'));
                foreach ($rows as $parent) {
                    self::assertTrue($parent->children->isInitialized());
                    self::assertCount(3, $parent->children);
                }
            }
        }
        $raw = $qb->getQuery()->setHint(QueryPaginator::HINT_FETCH_JOIN_COLLECTION, false);
        self::assertCount(1, \iterator_to_array($paging->paginate($raw, $this->factory->create(RangeType::class, ['limit' => 2, 'page' => 1]))));
    }

    public function testCursorUsesDatabaseValuesAfterFlushWithoutDetaching(): void
    {
        $qb = $this->builder(true);
        $em = $qb->getEntityManager();
        $original = $em->find(CursorRecord::class, 2);
        foreach (['ASC', 'DESC'] as $dir) {
            foreach ([false, true] as $join) {
                $ordered = (clone $qb)->orderBy('r.createdAt', $dir)->addOrderBy('r.id', $dir);
                if ($join) {
                    $ordered->leftJoin('r.children', 'c')->addSelect('c');
                }
                $chunks = \array_chunk('ASC' === $dir ? \range(1, 5) : \range(5, 1), 2);
                $cursor = null;
                foreach ([0, 1, 2, 1, 0] as $i => $index) {
                    $page = $this->factory->create(CursorType::class, ['limit' => 2, 'cursor' => $cursor]);
                    $rows = (new CursorQueryPaginator(composite: true))->paginate($ordered, $page);
                    self::assertSame($chunks[$index], \array_column($rows, 'id'));
                    $cursor = $i < 2 ? $page->getNextCursor() : $page->getPreviousCursor();
                }
                self::assertSame($original, $em->find(CursorRecord::class, 2));
                self::assertSame('000002', $original->createdAt->format('u'));
            }
        }
    }

    public function testParentsFirstRejectsQueriesThatDependOnTheirJoins(): void
    {
        $qb = $this->builder()->leftJoin('r.children', 'c')->addSelect('c');
        self::assertSame('r.id', CollectionPage::identifier($qb));
        self::assertNull(CollectionPage::identifier((clone $qb)->andWhere('c.id > 12')));
        self::assertNull(CollectionPage::identifier((clone $qb)->orderBy('c.id', 'ASC')));
        self::assertNull(CollectionPage::identifier((clone $qb)->groupBy('r.id')));
        self::assertNull(CollectionPage::identifier((clone $qb)->innerJoin('r.children', 'x')));
        self::assertNull(CollectionPage::identifier((clone $qb)->leftJoin('r.children', 'x', 'WITH', 'x.id > 11')));
        $page = $this->factory->create(CursorType::class, ['limit' => 2]);
        $rows = (new CursorQueryPaginator())->paginate($qb, $page, ['cursor_field' => 'r.id', 'cursor_getter' => fn ($r) => $r->id, 'sql_cursor' => ['collection_strategy' => 'parents_first']]);
        self::assertSame([1, 2], \array_column($rows, 'id'));
        self::assertSame('2', $page->getNextCursor());
        self::assertFalse($qb->getEntityManager()->getUnitOfWork()->tryGetById(['id' => 3], CursorRecord::class));
    }

    public function testShortFirstPageSkipsCountOnlyWhenSafe(): void
    {
        $qb = $this->builder();
        $numbered = new class extends QueryPaginator {
            public int $calls = 0;

            public function count(mixed $target, array $options = []): int
            {
                ++$this->calls;

                return parent::count($target, $options);
            }
        };
        $cursor = new class(composite: true) extends CursorQueryPaginator {
            public int $calls = 0;

            public function count(mixed $target, array $options = []): int
            {
                ++$this->calls;

                return parent::count($target, $options);
            }
        };
        $paging = new Paging(new PaginatorRegistry([$cursor, $numbered]));
        foreach ([$numbered, $cursor] as $paginator) {
            $isCursor = $paginator === $cursor;
            $sorted = $isCursor ? (clone $qb)->orderBy('r.createdAt', 'ASC')->addOrderBy('r.id', 'ASC') : $qb;
            foreach ([true, false] as $infer) {
                $page = $this->factory->create($isCursor ? ExtendedCursorType::class : RangeType::class, ['limit' => 10] + ($isCursor ? [] : ['page' => 1]));
                $paging->paginate($sorted, $page, ['sql_cursor' => ['infer_total' => $infer]]);
                self::assertSame(5, $page->getElementsCount());
                self::assertSame($infer ? 0 : 1, $paginator->calls);
            }
        }
        $numberedJoin = (clone $qb)->leftJoin('r.children', 'c')->select('r, c');
        self::assertSame('r.id', CollectionPage::identifier($numberedJoin));
        $short = $this->factory->create(RangeType::class, ['limit' => 10, 'page' => 1]);
        $paging->paginate($numberedJoin, $short);
        self::assertSame(5, $short->getElementsCount());
        self::assertSame(1, $numbered->calls);

        $last = $this->factory->create(RangeType::class, ['limit' => 2, 'page' => 3]);
        $paging->paginate($qb, $last);
        self::assertSame(5, $last->getElementsCount());
        self::assertSame(2, $numbered->calls);
    }

    public function testForcedStrategiesKeepCollectionPredicatesAndLookaheadIntact(): void
    {
        $qb = $this->builder()->leftJoin('r.children', 'c')->addSelect('c')->andWhere('c.id > :minimum')->setParameter('minimum', 30);
        $pager = new CursorQueryPaginator();
        foreach (['auto', 'parents_first', 'doctrine'] as $strategy) {
            $qb->getEntityManager()->clear();
            $page = $this->factory->create(ExtendedCursorType::class, ['limit' => 2]);
            $rows = $pager->paginate($qb, $page, ['cursor_field' => 'r.id', 'cursor_getter' => fn ($r) => $r->id, 'sql_cursor' => ['collection_strategy' => $strategy]]);
            self::assertSame([3, 4], \array_column($rows, 'id'));
            self::assertSame(3, $page->getElementsCount());
            self::assertSame('4', $page->getNextCursor());
        }
    }

    public function testParentCountRemovesOnlyHydrationJoins(): void
    {
        $qb = $this->builder()->leftJoin('r.children', 'c')->addSelect('c')->andWhere('r.id >= :min')->setParameter('min', 2)->setMaxResults(1)->setFirstResult(2);
        $before = $qb->getDQL();
        self::assertSame(4, CollectionPage::count($qb, 'r.id'));
        self::assertSame(4, (new QueryPaginator())->count($qb));
        self::assertSame(4, (new CursorQueryPaginator())->count($qb));
        self::assertSame($before, $qb->getDQL());
        self::assertSame(1, $qb->getMaxResults());
        self::assertSame(2, $qb->getFirstResult());
    }

    public function testDirectQueryClassificationUsesMappingAndRespectsOverrides(): void
    {
        $qb = $this->builder();
        $one = (clone $qb)->leftJoin('r.parent', 'p')->getQuery();
        $many = (clone $qb)->leftJoin('r.children', 'c')->getQuery();
        foreach ([$one, $many, $one, $many] as $query) {
            self::assertSame($many === $query, \ChamberOrchestra\PaginationBundle\Doctrine\Cursor\JoinStrategy::queryRequiresDistinct($query, 'auto'));
        }
        self::assertTrue(\ChamberOrchestra\PaginationBundle\Doctrine\Cursor\JoinStrategy::queryRequiresDistinct($one, true));
        self::assertFalse(\ChamberOrchestra\PaginationBundle\Doctrine\Cursor\JoinStrategy::queryRequiresDistinct($many, false));
    }
}
