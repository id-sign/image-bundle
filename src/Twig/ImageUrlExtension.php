<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Declares image_url(); the work is in ImageUrlRuntime, built only when the function is called.
 */
class ImageUrlExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('image_url', [ImageUrlRuntime::class, 'imageUrl']),
        ];
    }
}
