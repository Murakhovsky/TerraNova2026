<?php
declare(strict_types=1);

namespace App\Web\Seo;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

final readonly class PublicNavigationController
{
    public function __construct(private Environment $twig) {}

    public function __invoke(Request $request): Response
    {
        return new Response($this->twig->render('experience/public/site_map.html.twig', ['domainLinks' => PublicNavigationCatalog::domainLinks($request->getLocale())]));
    }
}
