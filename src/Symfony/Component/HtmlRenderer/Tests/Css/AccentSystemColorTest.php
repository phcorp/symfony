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
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AccentSystemColorTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testTheControlAccentDoesNotReplaceSystemColors(int $width, int $height, int $dpr, string $scheme)
    {
        $html = '<!doctype html><style>html{color-scheme:'.$scheme.'}p{color:AccentColorText;background:AccentColor;border:1px solid AccentColor}#accent{accent-color:orange}</style><p id="plain">Plain</p><p id="accent">Accent<span id="child">Child</span></p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $scheme, 'resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $plain = $result->getComputedStyle($document->getElementById('plain'));
        $accent = $result->getComputedStyle($document->getElementById('accent'));
        $child = $result->getComputedStyle($document->getElementById('child'));
        foreach (['color', 'background-color', 'border-top-color'] as $property) {
            self::assertSame($plain[$property], $accent[$property], $property);
        }
        self::assertSame('orange', $accent['accent-color']);
        self::assertSame('orange', $child['accent-color']);
        self::assertSame($plain['color'], $child['color']);
        self::assertSame($source, $document->saveHtml());
    }

    #[DataProvider('profiles')]
    public function testAnExplicitHostSystemPaletteIsSharedByComputedStylesAndPainting(int $width, int $height, int $dpr, string $scheme)
    {
        $html = '<!doctype html><p id="accent" style="color-scheme:'.$scheme.';accent-color:orange;color:AccentColorText;background:AccentColor">Accent</p>';
        $context = new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $scheme, 'resolution' => $dpr], '', ['accentcolor' => '#123456', 'accentcolortext' => '#fedcba']);
        $result = new HtmlRenderer()->render($html, $context);
        $style = $result->getComputedStyle($result->getDocument()->getElementById('accent'));
        self::assertSame('#fedcba', $style['color']);
        self::assertSame('#123456', $style['background-color']);
        $operations = $result->getDisplayList()->getOperations();
        $texts = array_values(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && 'Accent' === $operation['text']));
        self::assertCount(1, $texts);
        self::assertSame('#fedcba', $texts[0]['color']);
        self::assertCount(1, array_filter($operations, static fn (array $operation): bool => 'rectangle' === $operation['type'] && '#123456' === $operation['color']));
    }

    public static function profiles(): iterable
    {
        foreach (['light', 'dark'] as $scheme) {
            foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
                foreach ([1, 2] as $dpr) {
                    yield $scheme.' '.$width.'x'.$height.'@'.$dpr => [$width, $height, $dpr, $scheme];
                }
            }
        }
    }
}
