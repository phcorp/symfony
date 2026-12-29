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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class CaretMetadataTest extends TestCase
{
    public function testOptionalCaretMetadataHasPortableTypesAndLeavesTheDefaultUnchanged()
    {
        foreach ([
            [[], []],
            [['caret-shape' => 'auto', 'caret-animation' => 'auto'], []],
            [['caret-shape' => 'underscore'], ['shape' => 'underline']],
            [['caret-shape' => 'bar'], ['shape' => 'bar']],
            [['caret-shape' => 'block', 'caret-animation' => 'manual'], ['shape' => 'block', 'blink' => false]],
            [['caret-shape' => 'auto', 'caret-animation' => 'manual'], ['blink' => false]],
            [['caret-color' => '#123456'], []],
        ] as [$style, $expected]) {
            $box = new Box(null, 'block', $style + ['font-size' => '16px', 'line-height' => '16px'], [], 'X', null, new TextSelection(0, 0));
            $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100, 100);
            $operations = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $operation): bool => 'caret' === $operation['type']));
            $this->assertCount(1, $operations);
            $this->assertSame($expected, array_intersect_key($operations[0], ['shape' => true, 'blink' => true]));
            $this->assertSame(1.0, $operations[0]['width'], 'Metadata does not invent a graphical caret-width policy.');
            if (isset($style['caret-color'])) {
                $this->assertSame('#123456', $operations[0]['color']);
            }
            $this->assertSame($operations, json_decode(json_encode($operations, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR));
        }
    }

    public function testAnonymousTextInheritsCaretMetadataFromItsFormattingParent()
    {
        $text = new Box(null, 'block', [], [], 'X', null, new TextSelection(0, 0));
        $box = new Box(null, 'block', ['caret-shape' => 'underscore', 'caret-animation' => 'manual', 'caret-color' => '#123456'], [$text]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100, 100);
        $operations = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $operation): bool => 'caret' === $operation['type']));
        $this->assertCount(1, $operations);
        $this->assertSame('underline', $operations[0]['shape']);
        $this->assertFalse($operations[0]['blink']);
        $this->assertSame('#123456', $operations[0]['color']);
    }
}
