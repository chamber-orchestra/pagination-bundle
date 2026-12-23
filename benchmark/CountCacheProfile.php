<?php

declare(strict_types=1);

use ChamberOrchestra\PaginationBundle\CountCache;
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;
use ChamberOrchestra\PaginationBundle\Pagination\Type\Resolved\ResolvedPaginationType;
use ChamberOrchestra\PaginationBundle\Paginator\PaginatorRegistry;
use ChamberOrchestra\PaginationBundle\Paginator\QueryPaginator;
use ChamberOrchestra\PaginationBundle\Paging;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\RequestStack;
use Tests\Fixtures\Doctrine\DoctrineTestHelper;
use Tests\Fixtures\Entity\Book;

require \dirname(__DIR__).'/vendor/autoload.php';

// This benchmark must never connect to an application's database.
\putenv('PAGINATION_TEST_DB_URL=');
$em = DoctrineTestHelper::createEntityManager();
$db = $em->getConnection();
$table = $db->quoteIdentifier($em->getClassMetadata(Book::class)->getTableName());
$db->executeStatement("WITH RECURSIVE seq(n) AS (VALUES(1) UNION ALL SELECT n+1 FROM seq WHERE n<50000) INSERT INTO $table (title) SELECT 'Book ' || n FROM seq");
$qb = $em->getRepository(Book::class)->createQueryBuilder('b')
    ->where('b.title LIKE :pattern')->setParameter('pattern', 'Book %')->orderBy('b.id', 'ASC');
$type = new ResolvedPaginationType(new RangeType(new RequestStack()));
$paging = new Paging(new PaginatorRegistry([new QueryPaginator()]), new CountCache(new ArrayAdapter(), true, 60));
foreach ([20, 50, 100] as $limit) {
    $builder = $type->createBuilder('range', ['limit' => $limit, 'page' => 1]);
    $type->buildPagination($builder, $builder->getOptions());
    $page = $builder->getPagination();
    $options = ['count_cache' => ['key' => 'profile.books.all']];
    $samples = [[], []];
    for ($i = 0; $i < 32; ++$i) {
        foreach ($i % 2 ? [1, 0] : [0, 1] as $cached) {
            $em->clear();
            $start = \hrtime(true);
            $rows = \iterator_to_array($paging->paginate($qb, $page, $cached ? $options : []));
            $duration = (\hrtime(true) - $start) / 1000;
            if (\count($rows) !== $limit || 50000 !== $page->getElementsCount() || 1 !== $rows[0]->getId()) {
                throw new LogicException('Pagination mismatch');
            }
            if ($i > 0) {
                $samples[$cached][] = $duration;
            }
        }
    }
    \sort($samples[0]);
    \sort($samples[1]);
    \printf("%d items, median full page in us, uncached %.1f, cached %.1f\n", $limit, $samples[0][15], $samples[1][15]);
}
