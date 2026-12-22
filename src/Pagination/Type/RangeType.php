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
use ChamberOrchestra\PaginationBundle\Pagination\ExtendedPaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationInterface;
use ChamberOrchestra\PaginationBundle\Pagination\PaginationUtil;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Pagination type that produces numbered page links with a configurable sliding range.
 *
 * Primarily intended for Twig templates where users navigate via page numbers.
 */
class RangeType extends AbstractPaginationType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);

        $resolver->setDefaults([
            'page_range' => 8,
            'extended' => true,
        ]);
        // Range Type needs to know the elements amount
        $resolver->setAllowedValues('extended', true);

        $resolver->setAllowedTypes('page_range', 'int');
        $resolver->setNormalizer('page_range', function (Options $options, int $value) {
            $limit = \abs($value);
            if (!$limit) {
                throw new InvalidOptionsException("Parameter 'page_range' must be a positive int.");
            }

            return $limit;
        });
    }

    public function buildView(PaginationView $view, PaginationInterface $pagination, array $options = []): void
    {
        if (!$pagination instanceof ExtendedPaginationInterface) {
            throw new \LogicException(self::class.' requires an ExtendedPaginationInterface.');
        }

        $pagesCount = PaginationUtil::getPagesCount($pagination);
        $current = (int) $pagination->getPosition();

        if ($pagesCount < $current) {
            $current = $pagesCount;
        }

        /** @var int $pageRange */
        $pageRange = $options['page_range'];
        if ($pageRange > $pagesCount) {
            $pageRange = $pagesCount;
        }

        $proximity = \intdiv($pageRange, 2);
        $delta = $pageRange - $proximity;
        $offset = \min(\max(0, $current - $delta), $pagesCount - $pageRange);
        $pages = 0 === $pageRange ? [] : \range($offset + 1, $offset + $pageRange);

        // Keep the existing inclusive start/end window without adding beyond PHP_INT_MAX.
        $startPage = $current - $proximity;
        if ($startPage < 1) {
            $startPage = 1;
            $endPage = \min(1 + 2 * $proximity, $pagesCount);
        } elseif ($pagesCount - $current < $proximity) {
            $startPage = \max($pagesCount - 2 * $proximity, 1);
            $endPage = $pagesCount;
        } else {
            $endPage = $current + $proximity;
        }

        $view->vars = [
            'current' => $current,
            'pagesCount' => $pagesCount,
            'elementsCount' => $pagination->getElementsCount(),
            'start' => $startPage,
            'end' => $endPage,
            'previous' => $current - 1 > 0 ? $current - 1 : null,
            'next' => $current < $pagesCount ? $current + 1 : null,
            'pages' => $pages,
            'parameter' => $options['parameter'],
            'limit' => $options['limit'],
        ];
    }
}
