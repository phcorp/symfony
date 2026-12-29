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

final class ColumnOverflowFragmentTest extends TestCase
{
    #[DataProvider('provideOverflow')]
    public function testVisibleChildrenSurviveZeroHeightColumnFragments(string $size)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="columns" style="columns:2;column-gap:0;width:160px"><section id="owner" style="'.$size.'"><p>p1</p><p>p2</p><p>p3</p><p>p4</p></section></div><p id="after">C</p>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['p1', 'p2', 'p3', 'p4', 'C'], array_column($text, 'text'));
        $this->assertSame([[0.0, 0.0], [0.0, 16.0], [80.0, 0.0], [80.0, 16.0], [0.0, 32.0]], \array_map(static fn (array $op): array => [$op['x'], $op['y']], $text));
        $this->assertSame([[0.0, 0.0, 80.0, 0.0], [80.0, 0.0, 80.0, 0.0]], \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($document->getElementById('owner'))));
        $this->assertSame(32.0, $result->getBounds($document->getElementById('after'))[0]->y);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testOnlyTheFirstFragmentPaintsItsOwnDecorationWhileEffectsAndHitsContinue()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div style="columns:2;column-gap:0;width:160px"><section id="owner" style="height:0;border:1px solid red;background:lime;opacity:.5;transform:translateX(3px)"><p>p1</p><p>p2</p><p id="third">p3</p><p>p4</p></section></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $operations = $result->getDisplayList()->getOperations();
        $borders = array_values(array_filter($operations, static fn (array $op): bool => 'border' === $op['type']));
        $backgrounds = array_values(array_filter($operations, static fn (array $op): bool => 'rectangle' === $op['type']));
        $this->assertCount(1, $borders);
        $this->assertSame([0.0, 0.0, 80.0, 2.0], [$borders[0]['x'], $borders[0]['y'], $borders[0]['width'], $borders[0]['height']]);
        $this->assertCount(1, $backgrounds);
        $this->assertSame(2.0, $backgrounds[0]['height']);
        $this->assertCount(2, array_filter($operations, static fn (array $op): bool => 'push-opacity' === $op['type'] && .5 === $op['opacity']));
        $this->assertCount(2, array_filter($operations, static fn (array $op): bool => 'push-transform' === $op['type']));
        $this->assertSame($document->getElementById('third'), $result->getElementAt(85.0, 5.0));
    }

    public function testAnAncestorLegacyClipStillClipsTheOverflowingContinuation()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div style="position:absolute;clip:rect(0,90px,16px,0);width:160px"><div style="columns:2;column-gap:0"><section style="height:0"><p>p1</p><p>p2</p><p id="third">p3</p><p id="fourth">p4</p></section></div></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $this->assertSame($document->getElementById('third'), $result->getElementAt(85.0, 5.0));
        $this->assertNotSame($document->getElementById('third'), $result->getElementAt(95.0, 5.0));
        $this->assertNotSame($document->getElementById('fourth'), $result->getElementAt(85.0, 20.0));
        $this->assertTrue(array_any($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type'] && 90.0 === $op['width'] && 16.0 === $op['height']));
    }

    public static function provideOverflow(): iterable
    {
        yield 'height zero' => ['height:0'];
        yield 'maximum height zero' => ['max-height:0'];
    }
}
