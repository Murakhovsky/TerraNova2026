<?php
declare(strict_types=1);

namespace App\Web\Seo;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PublicNavigationExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('cos_public_navigation', [PublicNavigationCatalog::class, 'groups'])];
    }
}
