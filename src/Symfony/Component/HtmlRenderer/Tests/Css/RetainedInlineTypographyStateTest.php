<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedInlineTypographyStateTest extends TestCase
{
    #[DataProvider('provideViewports')]
    public function testComputedTypographyAndLanguageRefreshWithoutReplacingTheirSource(int $width, int $height, int $resolution)
    {
        $provider = new class implements HyphenatorInterface {
            public array $calls = [];

            public function hyphenate(string $word, string $language): array
            {
                $this->calls[] = [$word, $language];

                return [];
            }
        };
        $context = new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution], null, [], $provider);
        $session = new HtmlRenderer()->createSession('<p id="p"><span style="text-transform:uppercase">ABC</span></p>', $context);
        $document = $session->getDocument();
        $paragraph = $document->getElementById('p');
        $span = $document->querySelector('span');
        $paragraph->setAttribute('lang', 'en');
        $uppercase = $session->render();
        self::assertSame('uppercase', $uppercase->getComputedStyle($span)['text-transform']);
        self::assertSame('ABC', implode('', array_column(array_filter($uppercase->getDisplayList()->getOperations(), static fn (array $op) => 'text' === $op['type']), 'text')));
        self::assertSame([], $provider->calls);
        $span->setAttribute('style', 'text-transform:lowercase;letter-spacing:8px;hyphens:auto');
        $styles = new \Symfony\Component\HtmlRenderer\Css\StyleResolver($context->resourceLoader, $context->defaultFont, $context->textMeasurer, $context->mediaFeatures)->resolve($document, $width, $height);
        self::assertSame('lowercase', $styles[$span]['text-transform']);
        self::assertSame([], $provider->calls);
        $lowercase = $session->render();
        self::assertNotSame($uppercase, $lowercase);
        self::assertSame('lowercase', $lowercase->getComputedStyle($span)['text-transform']);
        self::assertSame('8px', $lowercase->getComputedStyle($span)['letter-spacing']);
        self::assertSame('auto', $lowercase->getComputedStyle($span)['hyphens']);
        self::assertSame('abc', implode('', array_column(array_filter($lowercase->getDisplayList()->getOperations(), static fn (array $op) => 'text' === $op['type']), 'text')));
        self::assertContains(['abc', 'en'], $provider->calls);
        $session->setContext($context->withViewport($width + 0.5, $height + 0.25));
        $resized = $session->render();
        self::assertNotSame($lowercase, $resized);
        self::assertSame('8px', $resized->getComputedStyle($span)['letter-spacing']);
        $span->textContent = 'alphabet';
        $session->render();
        self::assertNotEmpty($provider->calls);
        self::assertSame(['en'], array_values(array_unique(array_column($provider->calls, 1))));
        $provider->calls = [];
        $paragraph->setAttribute('lang', 'fr');
        $french = $session->render();
        self::assertNotEmpty($provider->calls);
        self::assertSame(['fr'], array_values(array_unique(array_column($provider->calls, 1))));
        self::assertSame($paragraph, $document->getElementById('p'));
        self::assertSame($span, $document->querySelector('span'));
        self::assertSame($document, $session->getDocument());
        self::assertSame('lowercase', $french->getComputedStyle($span)['text-transform']);
        self::assertSame('uppercase', $uppercase->getComputedStyle($span)['text-transform']);
        self::assertSame($french, $session->render());
    }

    public static function provideViewports(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $width.'x'.$height.'@'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
