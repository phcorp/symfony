<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Session;

use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

/** @internal */
final class ContextVariants
{
    public static function embedded(RenderingContext $context, float $width, float $height, ?string $userAgentStylesheet): RenderingContext
    {
        return self::copy($context, $width, $height, $userAgentStylesheet, $context->hyphenator);
    }

    public static function hyphenated(RenderingContext $context, HyphenatorInterface $hyphenator): RenderingContext
    {
        return self::copy($context, $context->width, $context->height, $context->userAgentStylesheet, $hyphenator);
    }

    public static function styleInputsDiffer(RenderingContext $current, RenderingContext $next): bool
    {
        return $current->resourceLoader !== $next->resourceLoader
            || $current->layoutMetrics !== $next->layoutMetrics
            || $current->defaultFont !== $next->defaultFont
            || $current->textMeasurer !== $next->textMeasurer
            || $current->mediaFeatures !== $next->mediaFeatures
            || $current->userAgentStylesheet !== $next->userAgentStylesheet
            || $current->colors !== $next->colors
            || $current->colorLookup !== $next->colorLookup
            || $current->allowUnitlessLengths !== $next->allowUnitlessLengths;
    }

    private static function copy(RenderingContext $context, float $width, float $height, ?string $userAgentStylesheet, ?HyphenatorInterface $hyphenator): RenderingContext
    {
        return new RenderingContext($width, $height, $context->textMeasurer, $context->resourceLoader, $context->layoutMetrics, $context->defaultFont, $context->mediaFeatures, $userAgentStylesheet, $context->colors, $hyphenator, $context->replacedContentResolver, $context->colorLookup, $context->allowUnitlessLengths, $context->stableMeasurements);
    }
}
