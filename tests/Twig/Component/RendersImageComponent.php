<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig\Component;

use IdSign\ImageBundle\Twig\Component\ImageComponent;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Runtime\EscaperRuntime;

/**
 * Renders the bundle template the way ux-twig-component's ComponentFactory and ComponentRenderer do — props written
 * through the PropertyAccessor, the rest handed to postMount() and then turned into attributes (the "attributes" key
 * unpacked, a direct attribute winning), public properties and #[ExposeInTemplate] methods
 * as variables, the component as "this" — without TwigBundle, which the bundle does not depend on.
 */
trait RendersImageComponent
{
    /**
     * @param array<string, mixed> $props props and attributes, as written on <twig:Image>
     */
    private static function renderComponent(ImageComponent $component, array $props): string
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        $attributes = [];
        foreach ($props as $name => $value) {
            if (property_exists($component, $name) && (new \ReflectionProperty($component, $name))->isPublic()) {
                $accessor->setValue($component, $name, $value);
            } else {
                $attributes[$name] = $value;
            }
        }
        $component->postMount($attributes);

        // The factory unpacks the "attributes" key only after postMount(); a direct attribute wins.
        $nested = $attributes['attributes'] ?? [];
        unset($attributes['attributes']);
        $attributes = [...(is_iterable($nested) ? $nested : []), ...$attributes];

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../templates', 'IdSignImage');
        $twig = new Environment($loader, ['strict_variables' => true]);
        // As TwigComponentExtension does: the attributes object prints its own escaped HTML.
        $twig->getRuntime(EscaperRuntime::class)->addSafeClass(ComponentAttributes::class, ['html']);

        return $twig->render('@IdSignImage/components/Image.html.twig', [
            ...self::exposedVariables($component),
            'attributes' => new ComponentAttributes($attributes, $twig->getRuntime(EscaperRuntime::class)),
            'this' => $component,
        ]);
    }

    /**
     * Public properties and #[ExposeInTemplate] methods, as ux-twig-component's ComponentProperties collects them.
     *
     * @return array<string, mixed>
     */
    private static function exposedVariables(object $component): array
    {
        $class = new \ReflectionClass($component);
        $variables = [];

        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $variables[$property->getName()] = $property->getValue($component);
        }

        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(ExposeInTemplate::class) as $attribute) {
                $name = $attribute->newInstance()->name ?? lcfirst((string) preg_replace('/^(get|is|has)/', '', $method->getName()));
                $variables[$name] = $method->invoke($component);
            }
        }

        return $variables;
    }

    private static function normalizeHtml(string $html): string
    {
        $html = trim((string) preg_replace('/\s+/', ' ', $html));

        return (string) preg_replace(['/\s+(\/?>)/', '/>\s+</'], ['$1', '><'], $html);
    }
}
