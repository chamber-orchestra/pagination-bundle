<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Twig;

use ChamberOrchestra\PaginationBundle\Pagination\PaginationFactory;
use ChamberOrchestra\PaginationBundle\Pagination\Type\RangeType;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Integrational\TwigKernel;
use Twig\Environment;

/**
 * render_pagination() through the real Twig of a Symfony kernel (routing, translation, strict variables): the links are those of the router, the query of the
 * request is kept and encoded. The same scenarios run on the stable Twig 3 and on the Twig 4 beta.
 */
final class PaginationRenderTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return TwigKernel::class;
    }

    private function twig(string $query): Environment
    {
        self::bootKernel(['debug' => true]);
        $request = Request::create('/articles/news?'.$query);
        $request->attributes->set('_route', 'articles');
        $request->attributes->set('_route_params', ['section' => 'news']);
        self::getContainer()->get('request_stack')->push($request);

        /** @var Environment $twig */
        $twig = self::getContainer()->get('test.twig');

        return $twig;
    }

    private function view(int $page, int $count = 85): PaginationView
    {
        /** @var PaginationFactory $factory */
        $factory = self::getContainer()->get('test.pagination_factory');
        $pagination = $factory->create(RangeType::class, ['page' => $page, 'limit' => 10, 'page_range' => 5]);
        $pagination->setElementsCount($count);

        return $pagination->createView();
    }

    #[Test]
    public function theSlidingTemplateRendersTheLinksOfTheRouter(): void
    {
        $twig = $this->twig('q=x');
        $view = $this->view(4);
        $html = $twig->createTemplate('{{ render_pagination(view) }}')->render(['view' => $view]);

        self::assertStringContainsString('<nav class="text-center pagination-container"', $html);
        self::assertStringContainsString('href="/articles/news?q=x&amp;page=5"', $html);
        self::assertStringContainsString('href="/articles/news?q=x&amp;page=9"', $html);
        // the first page has no page parameter
        self::assertStringContainsString('href="/articles/news?q=x"', $html);
        self::assertStringContainsString('rel="next"', $html);
        self::assertStringContainsString('page-item active', $html);
        // the translations of the bundle (the English file), not the keys
        self::assertStringNotContainsString('pagination.', $html);
    }

    #[Test]
    public function theQueryOfTheRequestIsEncodedAndTheResultIsHtml(): void
    {
        $twig = $this->twig('q='.\rawurlencode('"><script>alert(1)</script>').'&tag[]='.\rawurlencode('<b>'));
        $html = $twig->createTemplate('{{ render_pagination(view) }}')->render(['view' => $this->view(2)]);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('q=%22%3E%3Cscript%3Ealert%281%29%3C/script%3E', $html);
        self::assertStringNotContainsString('&lt;nav', $html);
        self::assertStringNotContainsString('&lt;ul', $html);
        self::assertStringContainsString('%3Cscript%3E', $html);
    }

    #[Test]
    public function aSinglePageRendersNothing(): void
    {
        $html = $this->twig('')->createTemplate('{{ render_pagination(view) }}')->render(['view' => $this->view(1, 5)]);

        self::assertSame('', \trim($html));
    }

    #[Test]
    public function anOverridingTemplateOfTheApplicationWins(): void
    {
        $twig = $this->twig('');
        $view = $this->view(2);

        self::assertSame('override current=2', \rtrim($twig->createTemplate('{{ render_pagination(view, "@Override/pagination/sliding.html.twig") }}')->render(['view' => $view])));
    }

    #[Test]
    public function viewParametersOverrideTheVariablesOfTheView(): void
    {
        $html = $this->twig('')->createTemplate('{{ render_pagination(view, "@ChamberOrchestraPagination/pagination/sliding.html.twig", {parameter: "p"}) }}')->render(['view' => $this->view(2)]);

        self::assertStringContainsString('href="/articles/news?p=3"', $html);
    }
}
