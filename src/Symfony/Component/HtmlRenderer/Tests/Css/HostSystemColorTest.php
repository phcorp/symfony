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

final class HostSystemColorTest extends TestCase
{
    #[DataProvider('provideSystemColors')]
    public function testHostSystemForegroundReachesComputedStylesAndDeclarativePaint(bool $lookup, string $scheme, string $declarations)
    {
        $calls = [];
        $resolve = static function (string $name, string $localScheme) use (&$calls): ?array {
            $calls[] = [$name, $localScheme];

            return 'canvastext' === $name ? ['light' === $localScheme ? [18 / 255, 52 / 255, 86 / 255] : [171 / 255, 205 / 255, 239 / 255], 1.0] : null;
        };
        $context = new RenderingContext(200, 100, null, null, null, null, ['prefers-color-scheme' => 'light' === $scheme ? 'dark' : 'light'], null, $lookup ? [] : ['canvastext' => 'light-dark(#123456,#abcdef)'], null, null, $lookup ? $resolve : null);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="color:CanvasText;color-scheme:'.$scheme.'"><svg id="image" width="16" height="16" style="'.$declarations.'"><rect width="16" height="16" fill="currentColor"/></svg></div>');
        $owner = $document->querySelector('#image');
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, $context);
        $result = $session->render();
        $expected = 'light' === $scheme ? '#123456' : '#abcdef';
        $this->assertSame($expected, $result->getComputedStyle($owner)['color']);
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame($expected, $images[0]['color']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->querySelector('#image'));
        $firstCalls = $calls;
        $this->assertSame($lookup, [] !== $firstCalls);
        $this->assertSame($result, $session->render());
        $this->assertSame($firstCalls, $calls);
        $session->invalidate();
        $this->assertSame($expected, $session->render()->getComputedStyle($owner)['color']);
        $this->assertSame($lookup ? [...$firstCalls, ...$firstCalls] : [], $calls);
    }

    public function testNullFallbackAndNoLookupKeepIdenticalDefaultColorsAndPaint()
    {
        foreach (['light', 'dark'] as $scheme) {
            foreach (\Symfony\Component\HtmlRenderer\Css\ColorValue::SYSTEM_COLORS as $name => $defaults) {
                $this->assertSame(\Symfony\Component\HtmlRenderer\Css\ColorValue::parse($name, $scheme), \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($name, $scheme, static fn (string $name): ?array => null));
            }
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="color-scheme:'.$scheme.';color:CanvasText"><svg id="image" width="16" height="16" style="color:initial"><rect width="16" height="16" fill="currentColor"/></svg></div>');
            $owner = $document->querySelector('#image');
            $renderer = new HtmlRenderer();
            $first = $renderer->render($document, new RenderingContext(200, 100, null, null, null, null, ['prefers-color-scheme' => $scheme]));
            $second = $renderer->render($document, new RenderingContext(200, 100, null, null, null, null, ['prefers-color-scheme' => $scheme], null, [], null, null, static fn (string $name, string $scheme): ?array => null));
            $this->assertSame($first->getComputedStyle($owner), $second->getComputedStyle($owner));
            $this->assertSame($first->getDisplayList()->getOperations(), $second->getDisplayList()->getOperations());
        }
    }

    public function testLookupPrecedesSystemAliasesAndOrdinaryNamedAliasesStayUnchanged()
    {
        $lookup = static fn (string $name, string $scheme): ?array => 'canvastext' === $name ? [[171 / 255, 205 / 255, 239 / 255], 1.0] : null;
        $context = new RenderingContext(200, 100, null, null, null, null, [], null, ['canvastext' => '#123456', 'red' => '#00ff00'], null, null, $lookup);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="system" style="color:CanvasText">system</p><p id="named" style="color:red">named</p><p style="color:#123456"><span id="explicit" style="color:currentColor">explicit</span></p>');
        $result = (new HtmlRenderer())->render($document, $context);
        $this->assertSame('#abcdef', $result->getComputedStyle($document->getElementById('system'))['color']);
        $this->assertSame('red', $result->getComputedStyle($document->getElementById('named'))['color']);
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($result->getComputedStyle($document->getElementById('named'))['color']));
        $this->assertSame('#123456', $result->getComputedStyle($document->getElementById('explicit'))['color']);
        $selfAlias = (new HtmlRenderer())->render('<p id="self" style="color:initial">self</p>', new RenderingContext(200, 100, null, null, null, null, [], null, ['canvastext' => 'CanvasText']));
        $this->assertSame('#000000', $selfAlias->getComputedStyle($selfAlias->getDocument()->getElementById('self'))['color']);
    }

    public function testInvalidationRefreshesTheSameHostLookupWithoutChangingItsSourceOwner()
    {
        $rgb = [18 / 255, 52 / 255, 86 / 255];
        $lookup = static function (string $name, string $scheme) use (&$rgb): ?array {
            return 'canvastext' === $name ? [$rgb, 1.0] : null;
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg id="image" width="16" height="16" style="color:initial"><rect width="16" height="16" fill="currentColor"/></svg>');
        $owner = $document->querySelector('#image');
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(200, 100, null, null, null, null, [], null, [], null, null, $lookup));
        $this->assertSame('#123456', $session->render()->getComputedStyle($owner)['color']);
        $rgb = [171 / 255, 205 / 255, 239 / 255];
        $session->invalidate();
        $result = $session->render();
        $this->assertSame('#abcdef', $result->getComputedStyle($owner)['color']);
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertSame('#abcdef', $images[0]['color']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->querySelector('#image'));
    }

    public function testRootCurrentColorUsesTheConfiguredInitialSystemForeground()
    {
        $context = new RenderingContext(200, 100, null, null, null, null, [], null, ['canvastext' => '#123456']);
        foreach (['currentColor', 'initial', 'inherit', 'unset'] as $keyword) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html{color:'.$keyword.'}</style><svg id="image" width="16" height="16"><rect width="16" height="16" fill="currentColor"/></svg>');
            $result = (new HtmlRenderer())->render($document, $context);
            $this->assertSame('#123456', $result->getComputedStyle($document->documentElement)['color']);
            $this->assertSame('#123456', $result->getComputedStyle($document->querySelector('#image'))['color']);
        }
    }

    public static function provideSystemColors(): iterable
    {
        foreach ([false, true] as $lookup) {
            foreach (['light', 'dark'] as $scheme) {
                foreach (['color:CanvasText', 'color:initial', 'color:inherit', 'color:currentColor', 'color:unset'] as $declarations) {
                    yield ($lookup ? 'lookup ' : 'map ').$scheme.' '.$declarations => [$lookup, $scheme, $declarations];
                }
            }
        }
    }
}
