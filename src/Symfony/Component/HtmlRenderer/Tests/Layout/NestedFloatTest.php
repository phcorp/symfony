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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NestedFloatTest extends TestCase
{
    #[DataProvider('provideNestedFloats')]
    public function testFloatsBelongToTheNearestFormattingContext(string $wrapper, string $after, float $expectedX, float $expectedY)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}.float{float:left;width:10.5px;height:64px}</style>'.$wrapper.'<p id="after" style="'.$after.'">C</p>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160, null, null, null, new FontStyle('monospace', 16, 16)));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'C' === $operation['text']));
        $this->assertCount(1, $text);
        $this->assertSame([$expectedX, $expectedY], [$text[0]['x'], $text[0]['y']]);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideNestedFloats(): iterable
    {
        yield 'ordinary parent' => ['<div><div class="float">F</div><p>T</p></div>', '', 10.5, 16.0];
        yield 'two ordinary parents' => ['<div><section><div class="float">F</div><p>T</p></section></div>', '', 10.5, 16.0];
        yield 'relative parent retains static exclusion' => ['<div style="position:relative;left:20px;top:8px"><div class="float">F</div><p>T</p></div>', '', 10.5, 16.0];
        yield 'transformed parent retains static exclusion' => ['<div style="transform:translate(20px,8px)"><div class="float">F</div><p>T</p></div>', '', 10.5, 16.0];
        yield 'positioned context isolates its float' => ['<div style="position:absolute"><div class="float">F</div><p>T</p></div>', '', 0.0, 0.0];
        yield 'columns isolate their floats' => ['<div style="column-count:2;column-gap:0;height:64px"><div class="float">F</div><p>T</p></div>', '', 0.0, 64.0];
        yield 'following clear' => ['<div><div class="float">F</div><p>T</p></div>', 'clear:both', 0.0, 64.0];
        yield 'right float' => ['<div><div class="float" style="float:right">F</div><p>T</p></div>', 'text-align:right', 141.5, 16.0];
        yield 'flow root contains its float' => ['<div style="display:flow-root"><div class="float">F</div><p>T</p></div>', '', 0.0, 64.0];
        yield 'flow root contains descendant float' => ['<div style="display:flow-root"><section><div class="float">F</div><p>T</p></section></div>', '', 0.0, 64.0];
        // Like Chrome, the cell is as narrow as the float, so the text goes below it and the cell grows past its height
        yield 'table cell isolates its float' => ['<div style="display:table-cell;height:64px"><div class="float">F</div><p>T</p></div>', '', 0.0, 80.0];
        yield 'table caption isolates its float' => ['<div style="display:table-caption;height:64px"><div class="float">F</div><p>T</p></div>', '', 0.0, 64.0];
        yield 'overflow isolates its float' => ['<div style="height:16px;overflow:hidden"><div class="float">F</div><p>T</p></div>', '', 0.0, 16.0];
    }
}
