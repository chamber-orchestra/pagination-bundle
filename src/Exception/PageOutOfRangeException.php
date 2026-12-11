<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\PaginationBundle\Exception;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The requested page lies beyond max_page / max_offset (or would overflow the SQL offset).
 * It is an HttpExceptionInterface, so Symfony renders it as 404 instead of a 500.
 */
class PageOutOfRangeException extends InvalidOptionsException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 404;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }
}
