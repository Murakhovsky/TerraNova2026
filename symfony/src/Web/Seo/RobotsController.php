<?php
declare(strict_types=1);

namespace App\Web\Seo;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RobotsController
{
    public function __invoke(Request $request): Response
    {
        $body = implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /workspace',
            'Disallow: /account',
            'Disallow: /api',
            'Disallow: /dev',
            'Disallow: /sales',
            'Disallow: /growth',
            'Disallow: /marketing',
            'Disallow: /product-management',
            'Disallow: /capital-markets',
            'Disallow: /cos/control-center',
            'Disallow: /cos/architecture',
            'Disallow: /cos/action',
            'Disallow: /cos/approval',
            'Disallow: /diagnostics',
            'Disallow: /spatial/manage',
            'Disallow: /spatial/edit',
            'Disallow: /property/submission/',
            'Disallow: /auth',
            'Disallow: /cabinet',
            'Disallow: /client-case',
            'Disallow: /property/manage',
            'Disallow: /property/listing',
            'Disallow: /property/edit',
            'Disallow: /property/submissions',
            'Sitemap: ' . $request->getSchemeAndHttpHost() . '/sitemap.xml',
            '',
        ]);

        return new Response($body, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
