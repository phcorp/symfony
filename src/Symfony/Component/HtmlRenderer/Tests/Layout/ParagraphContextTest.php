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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ParagraphContextTest extends TestCase
{
    #[DataProvider('provideMaps')]
    public function testLatinTextOfARightToLeftParagraphIsDrawnLeftToRightWhateverItsParagraphMap(string $mode, string $extra = '', ?string $body = null, int $expectedQueries = 1)
    {
        $queries = [];
        $provider = new class($queries, $mode) implements TextMeasurerInterface {
            public function __construct(private array &$queries, private string $mode)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                preg_match_all('/\X/u', $text, $matches);
                $positions = [0.0];
                $advance = 0.0;
                $context = str_contains($text, "\u{2066}");
                foreach ($matches[0] as $glyph) {
                    if (!\in_array($glyph, ["\u{2066}", "\u{2069}"], true)) {
                        $advance += 8.0;
                    } elseif ('origin' === $this->mode && "\u{2066}" === $glyph) {
                        $advance += 8.0;
                    }
                    $positions[] = $advance;
                }
                if ($context) {
                    $this->queries[] = $text;
                    if ('width' === $this->mode) {
                        $positions[\count($positions) - 1] += 8;
                        $advance += 8;
                    }
                    if ('count' === $this->mode) {
                        array_pop($positions);
                    }
                    if ('nonmonotonic' === $this->mode) {
                        $positions[3] = 0;
                    }
                }

                return new TextMetrics($advance, 12.8, 3.2, $context && 'null' !== $this->mode ? $positions : null, $context && 'clusters' === $this->mode ? [0, \count($matches[0])] : null);
            }
        };
        $body ??= '<p>aaa <span dir="ltr">bbb ccc ddd eee fff ggg</span> hhh</p>';
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0;padding:0;font:16px/16px monospace}p{width:160px;margin:0;direction:rtl;text-align:left}span{unicode-bidi:isolate}'.$extra.'</style>'.$body, new RenderingContext(160, 128, $provider, null, null, new FontStyle('monospace', 16, 16)));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $ops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type']));
        // The bidirectional algorithm runs over the lines, not over the measured paragraph: its map only gives carets,
        // and a Latin word is drawn right to left only with the neutrals around it that take the paragraph direction, or
        // when it overflows its line, which then keeps its logical layout
        foreach ($ops as $op) {
            $this->assertTrue('ltr' === $op['direction'] || $op['x'] < 0 || 1 !== preg_match('/^\p{L}+$/u', $op['text']), $op['text']);
        }
        $this->assertCount($expectedQueries, $queries);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame('rtl', $result->getComputedStyle($session->getDocument()->querySelector('p'))['direction']);
    }

    public static function provideMaps(): iterable
    {
        yield 'valid' => ['valid'];
        yield 'combining source cursor' => ['valid', '', '<p>aaa <span dir="ltr">b́bb ccc ddd eee fff ggg</span> hhh</p>'];
        yield 'width mismatch' => ['width'];
        yield 'origin mismatch' => ['origin'];
        yield 'nonmonotonic' => ['nonmonotonic'];
        yield 'null' => ['null'];
        yield 'incomplete map' => ['count'];
        yield 'map budget before provider' => ['valid', '', '<p>'.str_repeat('a', 270000).' <span dir="ltr">bbb</span> hhh</p>', 0];
        yield 'provider atomic clusters' => ['clusters'];
        yield 'preserved collapse' => ['valid', 'p{white-space-collapse:preserve}', null, 0];
        yield 'mixed font' => ['valid', 'span{font-size:20px}', null, 0];
        yield 'prewrap' => ['valid', 'p{white-space:pre-wrap}', null, 0];
        yield 'justify' => ['valid', 'p{text-align:justify}', null, 0];
        yield 'override' => ['valid', 'span{unicode-bidi:bidi-override}', null, 0];
        yield 'atomic' => ['valid', 'span{display:inline-block}', null, 0];
        yield 'root relative' => ['valid', 'p{position:relative;left:1px}', null, 0];
        yield 'root transform' => ['valid', 'p{transform:translateX(1px)}', null, 0];
        yield 'relative' => ['valid', 'span{position:relative;left:1px}', null, 0];
        yield 'break' => ['valid', '', '<p>aaa <span dir="ltr">bbb<br>ccc</span> hhh</p>', 0];
        yield 'replaced image' => ['valid', '', '<p>aaa <span dir="ltr">bbb</span><img width="8" height="8" src="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20width%3D%228%22%20height%3D%228%22%2F%3E"> hhh</p>', 0];
        yield 'tab' => ['valid', '', "<p>aaa <span dir=\"ltr\">bbb\tccc</span> hhh</p>", 0];
    }
}
