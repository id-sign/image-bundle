<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Declares image_attributes() and image_placeholder(); the work is in ImageAttributesRuntime, built only when a function
 * is called.
 */
class ImageAttributesExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('image_attributes', [ImageAttributesRuntime::class, 'imageAttributes']),
            new TwigFunction('image_placeholder', [ImageAttributesRuntime::class, 'imagePlaceholder']),
        ];
    }
}
