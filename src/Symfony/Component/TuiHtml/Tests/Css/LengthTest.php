<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class LengthTest extends TestCase
{
    public function testHugeLengthsAreClamped()
    {
        $this->assertSame(10000.0, self::offset('999999999999ch'));
        $this->assertSame(-10000.0, self::offset('-999999999ch'));
        $this->assertSame(10000.0, self::offset('calc(99999 * 99999)'));
    }

    public function testTabSize()
    {
        foreach (['4' => 4.0, '2.5' => 3.0, '6ch' => 6.0, '24px' => 3.0, '1000' => 64.0, '-2' => 4.0, 'wide' => 4.0] as $value => $expected) {
            [$session] = self::document('<style>p{margin:0;white-space:pre;tab-size:4;tab-size:'.$value.'}</style><p>A&#9;<span id="b">B</span></p>');
            $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->getElementById('b'))[0]->x / 8, (string) $value);
        }
    }

    #[DataProvider('provideLengths')]
    public function testToCells(string $value, ?int $expected, bool $vertical = false, ?CellSize $cell = null)
    {
        $cell ??= CellSize::default();
        if (null !== $expected && (!Length::isMath($value) || \in_array($this->dataName(), ['infinity is clamped', 'nan is zero'], true))) {
            $this->assertSame((float) $expected, self::offset($value, $vertical, $cell));

            return;
        }
        // The retained numeric parser also admits device numbers mixed with lengths.
        // This callback domain is not a claim that such sums are valid CSS dimensions.
        $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($cell->width, $cell->height));
        $number = self::evaluateNumericCorpus($value, $metrics, $cell, $vertical);
        $axis = $vertical ? $cell->height : $cell->width;
        $this->assertSame(null === $expected ? null : (float) $expected, null === $number ? null : $metrics->constrainLength($number * $axis, 'length', $vertical) / $axis);
    }

    public static function provideLengths(): iterable
    {
        yield 'unitless' => ['3', 3];
        yield 'zero' => ['0', 0];
        yield 'decimal' => ['1.4', 1];
        yield 'leading dot' => ['.6', 1];
        yield 'negative' => ['-2', -2];
        yield 'ch' => ['4ch', 4];
        yield 'lh' => ['2lh', 2, true];
        yield 'ch vertical' => ['4ch', 2, true];
        yield 'ex vertical' => ['calc(2ex + 2rch)', 2, true];
        yield 'lh horizontal' => ['1lh', 2];
        yield 'ch vertical at 2x' => ['4ch', 2, true, new CellSize(16, 32)];
        yield 'ex' => ['1ex', 1];
        yield 'root units' => ['calc(1rch + 2rex)', 3];
        yield 'rlh' => ['2rlh', 2, true];
        yield 'px horizontal' => ['16px', 2];
        yield 'px vertical' => ['16px', 1, true];
        yield 'px small but visible' => ['1px', 1];
        yield 'px at 2x' => ['16px', 2, false, new CellSize(16, 32)];
        yield 'calc' => ['calc(2ch + 16px)', 4];
        yield 'calc vertical' => ['calc(32px + 1lh)', 3, true];
        yield 'calc precedence' => ['calc(1 + 2 * 3)', 7];
        yield 'calc parentheses' => ['calc((1 + 2) * 3)', 9];
        yield 'calc division' => ['calc(9ch / 2)', 5];
        yield 'calc unary minus' => ['calc(-2ch + 5)', 3];
        yield 'calc nested' => ['calc(1 + calc(2 * 2))', 5];
        yield 'calc case' => ['CALC(1 + 1)', 2];
        yield 'calc rounds once' => ['calc(0.4 + 0.4 + 0.4)', 1];
        yield 'min' => ['min(10ch, 4)', 4];
        yield 'max' => ['max(1ch, calc(16px * 3))', 6];
        yield 'clamp' => ['clamp(2, 10, 6)', 6];
        yield 'clamp low' => ['clamp(2, 1, 6)', 2];
        yield 'clamp needs three' => ['clamp(1, 2)', null];
        yield 'calc percent' => ['calc(100% - 2ch)', null];
        yield 'calc by zero' => ['calc(4 / 0)', null];
        yield 'calc unclosed' => ['min(1, 2', null];
        yield 'calc garbage' => ['calc(1 ? 2)', null];
        yield 'round' => ['round(7.4)', 7];
        yield 'round half up' => ['round(-2.5)', -2];
        yield 'round up to a step' => ['round(up, 7.1, 2)', 8];
        yield 'round down' => ['round(down, -7.1)', -8];
        yield 'round to zero' => ['round(to-zero, -7.9, 2)', -6];
        yield 'round after conversion' => ['round(down, 15px)', 1];
        yield 'round needs a comma after the strategy' => ['round(up 7)', null];
        yield 'mod' => ['mod(-7, 3)', 2];
        yield 'rem' => ['rem(-7, 3)', -1];
        yield 'abs and sign' => ['calc(abs(-4) * sign(-1))', -4];
        yield 'pow' => ['pow(2, 3)', 8];
        yield 'sqrt' => ['sqrt(16)', 4];
        yield 'hypot' => ['hypot(3ch, 4ch)', 5];
        yield 'exp and log' => ['calc(log(exp(3)) + log(8, 2))', 6];
        yield 'sin of degrees' => ['calc(10 * sin(30deg))', 5];
        yield 'cos of turns' => ['calc(4 * cos(0.5turn))', -4];
        yield 'tan of radians' => ['calc(tan(0rad) + 2)', 2];
        yield 'angle outside trigonometry' => ['calc(30deg)', null];
        yield 'constants' => ['calc(pi + e)', 6];
        yield 'exponent' => ['calc(1e1 + 2)', 12];
        yield 'infinity is clamped' => ['calc(infinity * 1ch)', 10000];
        yield 'nan is zero' => ['sqrt(-1)', 0];
        yield 'unknown function' => ['foo(1)', null];
        yield 'unknown constant' => ['calc(tau)', null];
        yield 'px vertical at 2x' => ['32px', 2, true, new CellSize(16, 32)];
        yield 'em' => ['1em', 2];
        yield 'rem vertical' => ['2rem', 2, true];
        yield 'uppercase unit' => ['2CH', 2];
        yield 'whitespace' => [' 2 ', 2];
        yield 'percent' => ['50%', null];
        yield 'keyword' => ['auto', null];
        yield 'empty' => ['', null];
    }

    public function testNumbers()
    {
        $resolve = static fn (string $token): ?float => is_numeric($token) ? (float) $token : null;
        $this->assertSame(45.0, Length::evaluate('atan2(1, 1)', $resolve, 'deg'), 'Angles in degrees, like hues');
        $this->assertSame(90.0, Length::evaluate('asin(1)', $resolve, 'deg'));
        $this->assertSame(3.0, Length::evaluate('round(2.5)', $resolve));
        $this->assertNan(Length::evaluate('calc(nan)', $resolve));
        $this->assertInfinite(Length::evaluate('calc(infinity)', $resolve));
        $this->assertNull(Length::evaluate('calc(1px)', $resolve));
        $this->assertSame(120.0, Length::evaluate('calc(30deg + 0.25turn)', $resolve, 'deg'), 'A hue: angles and numbers in degrees');
        $this->assertEqualsWithDelta(5.0, Length::evaluate('calc(10 * sin(calc(30deg)))', $resolve), 1.0E-9, 'Through the functions nested in a trigonometric one');
    }

    public function testLinearSizes()
    {
        $cell = CellSize::default();
        $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer());
        $linear = static fn (string $value): ?array => Length::linear(static fn (float $room): ?float => self::evaluateNumericCorpus($value, $metrics, $cell, false, $room));
        $this->assertSame([100.0, -20.0], $linear('calc(100% - 20ch)'));
        $this->assertSame([40.0, 0.0], $linear('40%'));
        $this->assertSame([50.0, 2.0], $linear('calc(50% + 2)'));
        $this->assertNull($linear('min(50%, 30ch)'), 'Not a share plus columns.');
        $this->assertSame([0.0, 12.0], $linear('calc(10ch + 2)'), 'The generic Core linear solver also describes constant expressions.');
        $this->assertNull(self::evaluateNumericCorpus('calc(100% - 2ch)', $metrics, $cell), 'A percentage means nothing without a room.');
        foreach ([80 => 60.0, 10 => 0.0] as $columns => $expected) {
            [$session] = self::document('<div style="width:'.$columns.'ch"><div id="b" style="width:calc(100% - 20ch);height:1lh"></div></div>');
            $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->getElementById('b'))[0]->width / 8);
        }
    }

    public function testLengthMathInThePublicLayoutPipeline()
    {
        foreach (['calc(2ch + 16px)' => 4.0, 'calc(9ch / 2)' => 5.0, 'max(1ch, calc(16px * 3))' => 6.0, 'hypot(3ch, 4ch)' => 5.0] as $value => $expected) {
            $this->assertSame($expected, self::offset($value));
        }
    }

    private static function evaluateNumericCorpus(string $value, TerminalLayoutMetrics $metrics, CellSize $cell, bool $vertical = false, ?float $room = null): ?float
    {
        return Length::evaluate($value, static function (string $token) use ($metrics, $cell, $vertical, $room): ?float {
            if (is_numeric($token)) {
                return (float) $token;
            }
            if (!preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)([a-z%]+)$/i', $token, $matches)) {
                return null;
            }
            $number = (float) $matches[1];
            $unit = strtolower($matches[2]);
            if ('%' === $unit) {
                return null === $room ? null : $number * $room / 100;
            }
            $absolute = Length::absolute($number, $unit);
            if (null === $absolute && !\in_array($unit, ['ch', 'ex', 'rch', 'rex', 'lh', 'rlh', 'em', 'rem'], true)) {
                return null;
            }

            return $metrics->resolveUnit($number, $unit, $vertical, $absolute ?? $number) / ($vertical ? $cell->height : $cell->width);
        });
    }

    private static function offset(string $value, bool $vertical = false, ?CellSize $cell = null): float
    {
        $property = $vertical ? 'top' : 'left';
        [$session, $cell] = self::document('<div id="b" style="position:relative;'.$property.':'.htmlspecialchars($value, \ENT_QUOTES).';width:1ch;height:1lh"></div>', $cell);
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('b'))[0];

        return $vertical ? $bounds->y / $cell->height : $bounds->x / $cell->width;
    }

    private static function document(string $body, ?CellSize $cell = null): array
    {
        $cell ??= CellSize::default();
        $metrics = new TerminalTextMeasurer($cell->width, $cell->height);
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}</style>'.$body, new RenderingContext(640, 192, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, $cell->height)));
        $widget = new DocumentWidget($session, $metrics);
        $widget->setMediaContext(new MediaContext()->withCellSize($cell));
        $widget->render(new RenderContext(80, 12));

        return [$session, $cell];
    }
}
