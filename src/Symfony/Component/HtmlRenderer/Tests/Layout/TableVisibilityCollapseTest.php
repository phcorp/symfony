<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TableVisibilityCollapseTest extends TestCase
{
    #[DataProvider('provideCollapsedParts')]
    public function testCollapsedRowsKeepIntrinsicWidthsButRemoveTheirTracks(string $part, string $mode)
    {
        $html = '<!doctype html><style>html,body{margin:0}body{font:16px/16px monospace}table{border-collapse:'.$mode.';border-spacing:0}td{padding:0;height:16px}</style><table id="table"><tbody id="group"><tr id="first"><td id="cell" style="visibility:visible;background:blue">WIDEWIDE</td></tr></tbody><tbody><tr id="last"><td>X</td></tr></tbody></table>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $renderer = new HtmlRenderer();
        $normal = $renderer->render($document, new RenderingContext(200, 200));
        $document->getElementById($part)->setAttribute('style', 'visibility:collapse');
        $source = $document->saveHtml();
        $result = $renderer->render($document, new RenderingContext(200, 200));
        $this->assertSame(32.0, $normal->getBounds($document->getElementById('table'))[0]->height);
        $this->assertSame(16.0, $result->getBounds($document->getElementById('table'))[0]->height);
        $this->assertSame($normal->getBounds($document->getElementById('table'))[0]->width, $result->getBounds($document->getElementById('table'))[0]->width);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('first'))[0]->height);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('cell'))[0]->height);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('last'))[0]->y);
        $this->assertNotSame($document->getElementById('cell'), $result->getElementAt(1.0, 1.0));
        $this->assertSame([255, 255, 255, 255], \Symfony\Component\HtmlRenderer\Tests\BrowserReference\SolidPaintSampler::sample($result->getDisplayList(), 60.0, 5.0));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideSpanOrigins')]
    public function testRowSpansKeepVisibleOriginOverflowButSuppressCollapsedOrigins(bool $originCollapsed)
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>html,body{margin:0}body{font:16px/16px monospace}table{border-spacing:0}td{padding:0;height:16px}</style><table><tr style="'
            .($originCollapsed ? 'visibility:collapse' : '')
            .'"><td id="span" rowspan="2" style="visibility:visible;background:blue">A<br>B</td><td>X</td></tr><tr style="'
            .($originCollapsed ? '' : 'visibility:collapse')
            .'"><td>Y</td></tr><tr><td colspan="2">Z</td></tr></table>',
        );
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $this->assertSame($originCollapsed ? 0.0 : 16.0, $result->getBounds($document->getElementById('span'))[0]->height);
        if (!$originCollapsed) {
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'B' === $op['text']));
            $this->assertCount(1, $text);
            $this->assertSame(16.0, $text[0]['y'], 'Visible-origin spanning cell content may overflow its reduced track.');
        } else {
            $this->assertNotSame($document->getElementById('span'), $result->getElementAt(1.0, 1.0));
            $this->assertTrue(array_any($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type'] && 0.0 === $op['height']));
        }
    }

    public static function provideSpanOrigins(): iterable
    {
        yield 'visible origin crossing a collapsed row' => [false];
        yield 'collapsed origin crossing a visible row' => [true];
    }

    public function testAVisibleRowCannotOverrideItsCollapsedGroup()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>html,body{margin:0}body{font:16px/16px monospace}table{border-spacing:0}'
            .'td{padding:0;height:16px}</style><table id="table"><tbody style="visibility:collapse">'
            .'<tr id="first" style="visibility:visible"><td id="cell" style="background:blue">WIDEWIDE</td></tr>'
            .'<tr><td>Y</td></tr></tbody><tbody><tr id="last"><td>Z</td></tr></tbody></table>',
        );
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $this->assertSame(16.0, $result->getBounds($document->getElementById('table'))[0]->height);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('first'))[0]->height);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('last'))[0]->y);
        $this->assertSame([255, 255, 255, 255], \Symfony\Component\HtmlRenderer\Tests\BrowserReference\SolidPaintSampler::sample($result->getDisplayList(), 60.0, 5.0));
    }

    public static function provideCollapsedParts(): iterable
    {
        foreach (['separate', 'collapse'] as $mode) {
            yield 'row '.$mode => ['first', $mode];
            yield 'row group '.$mode => ['group', $mode];
        }
    }
}
