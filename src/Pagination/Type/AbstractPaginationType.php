<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\Pagination\Type;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use ChamberOrchestra\PaginationBundle\Exception\RuntimeException;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationConfigBuilder;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

abstract class AbstractPaginationType implements PaginationTypeInterface
{
    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'parameter' => 'page',
            'limit' => 12, // maximum number of items per page
            'page' => null, // current page, if null request parameter will be used
            'extended' => false, // does pagination need to know the entries amount
            'max_limit' => null, // upper bound for 'limit', null = unbounded
            'max_page' => 1_000_000, // upper bound for 'page', null = unbounded
            'max_offset' => null, // upper bound for (page - 1) * limit, null = unbounded
        ]);

        $resolver->setAllowedTypes('max_limit', ['int', 'null']);
        $resolver->setAllowedTypes('max_page', ['int', 'null']);
        $resolver->setAllowedTypes('max_offset', ['int', 'null']);

        $resolver->setAllowedTypes('extended', 'bool');
        $resolver->setAllowedTypes('parameter', 'string');
        $resolver->setAllowedTypes('limit', 'int');
        $resolver->setNormalizer('limit', Normalizer\LimitNormalizer::normalize(...));

        $resolver->setAllowedTypes('page', ['int', 'null']);
        $requestStack = $this->requestStack;
        $resolver->setNormalizer('page', function (Options $options, ?int $value) use ($requestStack): int {
            if (null === $value) {
                $request = $requestStack->getMainRequest();
                if (null === $request) {
                    throw new RuntimeException('No main request available.');
                }

                /** @var string $parameter */
                $parameter = $options['parameter'];
                $value = $request->query->getInt($parameter, 1);
            }

            // abs(PHP_INT_MIN) is a float, so clamp instead; page < 1 means the first page
            $page = \max(1, $value);

            /** @var int|null $maxPage */
            $maxPage = $options['max_page'];
            if (null !== $maxPage && $page > $maxPage) {
                throw new InvalidOptionsException(\sprintf("Parameter 'page' must not exceed %d.", $maxPage));
            }

            /** @var int $limit */
            $limit = $options['limit'];
            /** @var int|null $maxOffset */
            $maxOffset = $options['max_offset'];
            // compare before multiplying: (page - 1) * limit must neither overflow nor exceed max_offset
            if ((null !== $maxOffset ? \intdiv(\max(0, $maxOffset), $limit) : \intdiv(\PHP_INT_MAX, $limit)) < $page - 1) {
                throw new InvalidOptionsException("Parameter 'page' is out of the allowed offset range.");
            }

            return $page;
        });
    }

    public function buildPagination(PaginationConfigBuilder $builder, array $options): void
    {
        /** @var int $page */
        $page = $options['page'];
        /** @var int $limit */
        $limit = $options['limit'];
        /** @var bool $extended */
        $extended = $options['extended'];

        $builder
            ->setPosition($page)
            ->setLimit($limit)
            ->setExtended($extended);
    }

    public function buildView(PaginationView $view, PaginationInterface $pagination, array $options): void
    {
        /** @var string $parameter */
        $parameter = $options['parameter'];
        /** @var int $limit */
        $limit = $options['limit'];

        /** @var array<string, mixed> $merged */
        $merged = \array_replace_recursive($view->vars, [
            'parameter' => $parameter,
            'limit' => $limit,
        ]);
        $view->vars = $merged;
    }
}
