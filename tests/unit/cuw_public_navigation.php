<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
spl_autoload_register(static function(string $name) use ($root): void {
    if (str_starts_with($name, 'App\\')) {
        $path = $root.'/symfony/src/'.str_replace('\\', '/', substr($name, 4)).'.php';
        if (is_file($path)) require $path;
    }
});

use App\Web\Seo\PublicNavigationCatalog;

$paths = PublicNavigationCatalog::indexablePaths();
if (count($paths) !== count(array_unique($paths))) throw new RuntimeException('Duplicate SEO links');
foreach ($paths as $path) {
    if (preg_match('~^/(workspace|admin|api|auth|dev)(/|$)~', $path) || $path === '/property/favour') {
        throw new RuntimeException('Private SEO link: '.$path);
    }
}
foreach (['en','uk','de','fr','pl'] as $locale) {
    $links = PublicNavigationCatalog::domainLinks($locale);
    if (!$links || !in_array('/cos/'.$locale, $paths, true)) throw new RuntimeException('Locale missing: '.$locale);
    foreach ($links as $path => $label) {
        if (!str_starts_with($path, '/cos/'.$locale.'/domains/') || !in_array($path, $paths, true) || !$label) {
            throw new RuntimeException('Missing localized domain: '.$path);
        }
    }
}
echo "Public navigation: ".count($paths)." unique public destinations; five localized COS domain catalogs.\n";
