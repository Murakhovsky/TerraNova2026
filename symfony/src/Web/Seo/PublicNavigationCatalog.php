<?php
declare(strict_types=1);

namespace App\Web\Seo;

use App\Application\Content\Service\PublicCosCatalog;

/** Public destinations only: never derive SEO links from authenticated or API routes. */
final class PublicNavigationCatalog
{
    public static function groups(): array
    {
        return [
            'nav.public_company' => [
                '/' => 'nav.public_home', '/terra-nova' => 'Terra Nova', '/agency' => 'nav.public_agency',
                '/services' => 'nav.public_services', '/partners' => 'nav.public_partners', '/team' => 'nav.public_team',
                '/cases' => 'nav.public_cases', '/vacancies' => 'nav.public_jobs', '/contacts' => 'nav.public_contacts',
            ],
            'nav.public_property' => [
                '/property/catalog' => 'nav.public_catalog', '/property/map' => 'nav.public_map',
                '/property/submit' => 'nav.public_submit', '/property/favour' => 'nav.public_favourites',
            ],
            'nav.public_platform' => [
                '/cos/uk' => 'COS · Українська', '/cos/en' => 'COS · English', '/cos/de' => 'COS · Deutsch',
                '/cos/fr' => 'COS · Français', '/cos/pl' => 'COS · Polski', '/it' => 'IT', '/art' => 'Art',
                '/blog' => 'nav.public_blog',
            ],
        ];
    }

    public static function domainLinks(string $locale): array
    {
        $catalog = new PublicCosCatalog();
        $landing = $catalog->landing($locale);
        $links = [];
        foreach ($landing['domains'] as $slug => $domain) {
            $links['/cos/' . $landing['lang'] . '/domains/' . rawurlencode($slug)] = $domain['title'];
        }
        return $links;
    }

    public static function indexablePaths(): array
    {
        $paths = [];
        foreach (self::groups() as $links) array_push($paths, ...array_keys($links));
        foreach ((new PublicCosCatalog())->landing('en')['languages'] as $locale) {
            array_push($paths, ...array_keys(self::domainLinks($locale)));
        }
        // Personal favourites are session-dependent, not a public search result.
        return array_values(array_diff($paths, ['/property/favour']));
    }
}
