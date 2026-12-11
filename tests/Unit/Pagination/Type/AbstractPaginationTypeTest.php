<?php

declare(strict_types=1);

namespace Tests\Unit\Pagination\Type;

use ChamberOrchestra\PaginationBundle\Exception\RuntimeException;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationConfigBuilder;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\Type\AbstractPaginationType;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class AbstractPaginationTypeTest extends TestCase
{
    public function testConfigureOptionsUsesRequestParameter(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request(['page' => 4]));

        $type = new class($stack) extends AbstractPaginationType {
        };

        $resolver = new OptionsResolver();
        $type->configureOptions($resolver);

        $options = $resolver->resolve([]);

        $this->assertSame(4, $options['page']);
        $this->assertSame(12, $options['limit']);
    }

    public function testConfigureOptionsThrowsWithoutRequest(): void
    {
        $type = new class(new RequestStack()) extends AbstractPaginationType {
        };

        $resolver = new OptionsResolver();
        $type->configureOptions($resolver);

        $this->expectException(RuntimeException::class);
        $resolver->resolve(['page' => null]);
    }

    public function testBuildPaginationSetsBuilderValues(): void
    {
        $type = new class(new RequestStack()) extends AbstractPaginationType {
            public function buildView(PaginationView $view, PaginationInterface $pagination, array $options): void
            {
            }
        };

        $builder = $this->createMock(PaginationConfigBuilder::class);
        $builder->expects($this->once())->method('setPosition')->with(2)->willReturnSelf();
        $builder->expects($this->once())->method('setLimit')->with(5)->willReturnSelf();
        $builder->expects($this->once())->method('setExtended')->with(false)->willReturnSelf();

        $type->buildPagination($builder, [
            'page' => 2,
            'limit' => 5,
            'extended' => false,
        ]);
    }

    public function testConfigureOptionsRejectsInvalidLimit(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request(['page' => 1]));

        $type = new class($stack) extends AbstractPaginationType {
        };

        $resolver = new OptionsResolver();
        $type->configureOptions($resolver);

        $this->expectException(\ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException::class);
        $resolver->resolve(['limit' => 0]);
    }

    public function testRequestPageOutOfRangeIsHttp404(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request(['page' => '1000001']));
        $type = new class($stack) extends AbstractPaginationType {
        };
        $resolver = new OptionsResolver();
        $type->configureOptions($resolver);

        try {
            $resolver->resolve([]);
            $this->fail('Expected PageOutOfRangeException');
        } catch (\ChamberOrchestra\PaginationBundle\Exception\PageOutOfRangeException $e) {
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface::class, $e);
            $this->assertInstanceOf(\ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException::class, $e);
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function testPageBounds(array $input, ?int $expected): void
    {
        $stack = new RequestStack();
        $stack->push(new Request($input['query'] ?? []));
        $type = new class($stack) extends AbstractPaginationType {
        };
        $resolver = new OptionsResolver();
        $type->configureOptions($resolver);

        if (null === $expected) {
            $this->expectException(\ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException::class);
        }
        $options = $resolver->resolve($input['options'] ?? []);
        $this->assertSame($expected, $options['page']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function pages(): iterable
    {
        yield 'zero' => [['query' => ['page' => '0']], 1];
        yield 'negative' => [['query' => ['page' => '-5']], 1];
        yield 'explicit zero' => [['options' => ['page' => 0]], 1];
        yield 'int min' => [['options' => ['page' => \PHP_INT_MIN]], 1];
        yield 'int max' => [['query' => ['page' => (string) \PHP_INT_MAX]], null];
        yield 'over max_page' => [['options' => ['page' => 1_000_001]], null];
        yield 'at max_page' => [['options' => ['page' => 1_000_000]], 1_000_000];
        yield 'over max_offset' => [['options' => ['page' => 500, 'max_offset' => 1000]], null];
        yield 'at max_offset' => [['options' => ['page' => 84, 'max_offset' => 1000]], 84];
        yield 'over max_limit' => [['options' => ['limit' => 101, 'max_limit' => 100]], null];
        yield 'limit int min' => [['options' => ['limit' => \PHP_INT_MIN]], null];
    }
}
