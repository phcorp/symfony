<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PositionedOverflowEscapeTest extends TestCase
{
    #[DataProvider('provideClippingCases')]
    public function testOverflowBetweenPositionedContentAndItsContainingBlock(string $position, string $container, string $clip, bool $visible)
    {
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#outer{'.$container.'width:160px;height:160px}#clip{'.$clip.'width:80px;height:32px}#target{position:'.$position.';top:64px;left:0;width:64px;height:16px;background:red}</style><div id="outer"><div id="clip"><div id="target">BADGE</div></div></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(800, 600));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->getElementById('target');
        $result = $session->render();
        $bounds = $result->getBounds($target)[0];
        $this->assertSame([0.0, 64.0, 64.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame($visible ? $target : $document->getElementById('outer'), $result->getElementAt(1, 65));
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step): bool => 'content' === $step['type'] && 'BADGE' === $step['fragment']->text));
        $this->assertCount(1, $steps);
        $this->assertSame($visible, null !== PaintOrder::point($steps[0], 1, 65));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideEmptyPaths')]
    public function testPositionedContentDoesNotEscapeAnExistingEmptyPath(string $position, string $path, string $layer)
    {
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0}#outer{position:relative;width:160px;height:160px}#clip{clip-path:'.$path.';'.$layer.'width:80px;height:32px}#target{position:'.$position.';top:64px;left:0;width:64px;height:16px;background:red}</style><div id="outer"><div id="clip"><div id="target">BADGE</div></div></div>', new RenderingContext(800, 600));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $target = $document->getElementById('target');
        $this->assertSame([64.0, 16.0], [$result->getBounds($target)[0]->y, $result->getBounds($target)[0]->height]);
        $this->assertSame($document->getElementById('outer'), $result->getElementAt(1, 65));
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step): bool => 'content' === $step['type'] && 'BADGE' === $step['fragment']->text));
        $this->assertCount(1, $steps);
        $this->assertNull(PaintOrder::point($steps[0], 1, 65));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideEmptyPaths(): iterable
    {
        foreach (['absolute', 'fixed'] as $position) {
            foreach (['inset(50%)', 'rect(0 0 0 0)'] as $path) {
                foreach (['', 'opacity:.5;'] as $layer) {
                    yield [$position, $path, $layer];
                }
            }
        }
    }

    #[DataProvider('provideLegacyClipOwners')]
    public function testLegacyClipRetainsItsApplicableOwnerScope(string $position, string $ownerPosition, bool $clipped)
    {
        $session = new HtmlRenderer()->createSession(
            '<style>html,body{margin:0}#outer{position:relative;width:160px;height:160px}#clip{position:'
            .$ownerPosition
            .';clip:rect(0px,0px,0px,0px);width:80px;height:32px}#target{position:'
            .$position
            .';top:64px;left:0;width:64px;height:16px;background:red}</style><div id="outer"><div id="clip"><div id="target">BADGE</div></div></div>',
            new RenderingContext(800, 600),
        );
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame($document->getElementById($clipped ? 'outer' : 'target'), $result->getElementAt(1, 65));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideLegacyClipOwners(): iterable
    {
        foreach (['absolute', 'fixed'] as $position) {
            yield [$position, 'relative', false];
            yield [$position, 'absolute', true];
        }
    }

    #[DataProvider('provideContextLayers')]
    public function testContainingBlockOverflowSurvivesAnIntermediateContext(string $position, string $layer)
    {
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0}#outer{transform:translate(0px);overflow:hidden;width:160px;height:32px}#layer{'.$layer.'}#target{position:'.$position.';top:64px;left:0;width:64px;height:16px}</style><div id="outer"><div id="layer"><div id="target">BADGE</div></div></div>', new RenderingContext(800, 600));
        $result = $session->render();
        $target = $session->getDocument()->getElementById('target');
        $this->assertSame(64.0, $result->getBounds($target)[0]->y);
        $this->assertNotSame($target, $result->getElementAt(1, 65));
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step): bool => 'content' === $step['type'] && 'BADGE' === $step['fragment']->text));
        $this->assertCount(1, $steps);
        $this->assertNull(PaintOrder::point($steps[0], 1, 65));
    }

    #[DataProvider('provideContextLayers')]
    public function testShapeClipSurvivesAnIntermediateContext(string $position, string $layer)
    {
        $session = new HtmlRenderer()->createSession(
            '<style>html,body{margin:0}#outer{position:relative;width:160px;height:160px}#clip{clip-path:inset(50%);width:80px;height:32px}#layer{'
            .$layer
            .'}#target{position:'
            .$position
            .';top:64px;left:0;width:64px;height:16px}</style><div id="outer"><div id="clip"><div id="layer"><div id="target">BADGE</div></div></div></div>',
            new RenderingContext(800, 600),
        );
        $result = $session->render();
        $target = $session->getDocument()->getElementById('target');
        $this->assertSame(64.0, $result->getBounds($target)[0]->y);
        $this->assertSame($session->getDocument()->getElementById('outer'), $result->getElementAt(1, 65));
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step): bool => 'content' === $step['type'] && 'BADGE' === $step['fragment']->text));
        $this->assertCount(1, $steps);
        $this->assertNull(PaintOrder::point($steps[0], 1, 65));
    }

    public static function provideContextLayers(): iterable
    {
        foreach (['absolute', 'fixed'] as $position) {
            yield [$position, 'opacity:.5;'];
            yield [$position, 'isolation:isolate;'];
            yield [$position, 'position:relative;'];
        }
    }

    public static function provideClippingCases(): iterable
    {
        foreach (['absolute', 'fixed', 'relative'] as $position) {
            foreach (['', 'position:relative;', 'transform:translate(0px);', 'opacity:.5;'] as $container) {
                foreach (['overflow:hidden;', 'overflow:clip;', 'overflow:hidden;position:relative;', 'overflow:hidden;transform:translate(0px);'] as $clip) {
                    $visible = 'relative' !== $position && !str_contains($clip, 'transform') && ('fixed' === $position || !str_contains($clip, 'position'));
                    yield $position.' '.$container.' '.$clip => [$position, $container, $clip, $visible];
                }
            }
        }
    }
}
