<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Font;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

final class ParagraphMeasurementReuseTest extends TestCase
{
    #[DataProvider('provideWrappers')]
    public function testChangedNativeSourceCannotReuseEarlierParagraphMetrics(bool $wrapped)
    {
        $before = str_repeat('a ', 150).'A';
        $after = str_repeat('b ', 250).'B';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p><span id="text">'.$before.'</span></p>');
        $span = $document->getElementById('text');
        $node = $span->firstChild;
        $this->assertInstanceOf(\Dom\Text::class, $node);
        $provider = new class($node, $before, $after) implements TextMeasurerInterface {
            public array $seen = [];

            public function __construct(private \Dom\Text $node, private string $before, private string $after)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->seen[$text] = true;
                if ($text === $this->before) {
                    $this->node->textContent = $this->after;
                }

                return new TextMetrics(LineBreaks::graphemeCount($text) / 100, 8, 2);
            }
        };
        // A measurer that changes the text of an inline element gets the new text measured too
        $box = $wrapped ? new Box($span, 'inline', [], [new Box($node, 'inline', [], [])]) : new Box($node, 'inline', [], []);
        $fragment = new LayoutEngine($provider)->layout($box, 100, 100);
        $ops = new Painter($provider)->paint($fragment)->getOperations();
        $text = array_values(array_filter($ops, static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame([$after], array_column($text, 'text'));
        // The advance of 5.01 of its one text item, rounded up to layout units of 1/64 pixel like Chrome's
        $this->assertSame(321 / 64, $fragment->bounds->width);
        $this->assertArrayHasKey($before, $provider->seen);
        $this->assertArrayHasKey($after, $provider->seen);
    }

    public static function provideWrappers(): iterable
    {
        yield 'a text box' => [false];
        yield 'a text box in an inline element' => [true];
    }
}
