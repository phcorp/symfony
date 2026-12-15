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
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class UnitlessMathDomainTest extends TestCase
{
    public function testTheOriginalMixedMathUsesTheExplicitDeviceLengthDomain()
    {
        foreach ([8.0, 10.0, 12.0] as $domain) {
            [$session] = self::session('padding:calc(16px * 2) max(1ch, 3);max-width:min(40ch, 100)', $domain);
            $result = $session->render();
            $bounds = $result->getBounds($session->getDocument()->getElementById('subject'))[0];
            $this->assertSame(40 * $domain, $bounds->width);
            $this->assertSame(80.0, $bounds->height);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame(3 * $domain, $text[0]['x']);
            $this->assertSame(32.0, $text[0]['y']);
        }
    }

    #[DataProvider('provideMath')]
    public function testScalarLengthsAndFactorsKeepTheirDifferentRoles(string $value, float $expected)
    {
        [$session] = self::session('width:'.$value, 10.0);
        $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->getElementById('subject'))[0]->width);
    }

    public static function provideMath(): iterable
    {
        yield ['calc(1 + 1)', 20.0];
        yield ['max(1ch, 3)', 30.0];
        yield ['min(40ch, 100)', 400.0];
        yield ['calc(16px * 2)', 32.0];
        yield ['calc(20% + 2)', 220.0];
        yield ['calc(16px / 8px)', 20.0];
    }

    public function testOrdinaryCssMathPreservesItsFloatBitsAndFullProviderTrace()
    {
        foreach (['calc(0.1px + 0.2px)', 'calc(1px / 7)', 'calc(12.3456789px / 7.1)'] as $value) {
            $records = [];
            foreach ([false, true] as $enabled) {
                [$session, $metrics] = self::session('width:'.$value, 10.0, $enabled);
                $result = $session->render();
                $records[] = [pack('d', $result->getBounds($session->getDocument()->getElementById('subject'))[0]->width), $metrics->trace, $result->getDisplayList()->getOperations()];
            }
            $this->assertSame($records[0], $records[1]);
        }
    }

    public function testReplayUsesCapturedPrimitivesWithoutRepeatingTheirQueries()
    {
        [$session, $metrics] = self::session('width:min(40ch, 100)', 10.0);
        $session->render();
        $units = array_values(array_filter($metrics->trace, static fn (array $call): bool => 'unit' === $call[0] && ('ch' === $call[2] || 1.0 === $call[1] && '' === $call[2])));
        $this->assertSame([['unit', 40.0, 'ch', false, 320.0], ['unit', 1.0, '', false, 1.0]], $units);
    }

    public function testMutableDeviceUnitsAreReadAgainBetweenLayouts()
    {
        [$session, $metrics] = self::session('max-width:min(40ch, 100)', 8.0);
        foreach ([8.0, 10.0, 8.0] as $domain) {
            $metrics->domain = $domain;
            $session->invalidate();
            $this->assertSame(40 * $domain, $session->render()->getBounds($session->getDocument()->getElementById('subject'))[0]->width);
        }
    }

    public function testInvalidNonfiniteAndExistingTokenBoundsStayIntact()
    {
        foreach ([['calc(NaN * 1px)', 0.0], ['calc(-infinity * 1px)', 0.0], ['calc(infinity * 1px)', 1000.0], ['calc(nope + 1)', 17.0]] as [$value, $expected]) {
            [$session] = self::session('width:17px;width:'.$value, 10.0);
            $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->getElementById('subject'))[0]->width);
        }
        [$valid] = self::session('width:calc('.str_repeat('1 + ', 1022).'1)', 10.0);
        $this->assertSame(10230.0, $valid->render()->getBounds($valid->getDocument()->getElementById('subject'))[0]->width);
        [$excess] = self::session('width:17px;width:calc('.str_repeat('1 + ', 1023).'1)', 10.0);
        $this->assertSame(17.0, $excess->render()->getBounds($excess->getDocument()->getElementById('subject'))[0]->width);
    }

    public function testNumericTabMathRemainsACountOfMeasuredSpaces()
    {
        foreach ([false, true] as $enabled) {
            [$session] = self::session('white-space:pre;tab-size:calc(4 + 4)', 10.0, $enabled, 'A&#9;<span id="b">B</span>');
            $this->assertSame(64.0, $session->render()->getBounds($session->getDocument()->getElementById('b'))[0]->x);
        }
    }

    private static function session(string $css, float $domain, bool $unitless = true, string $text = 'X'): array
    {
        $metrics = new class($domain) implements LayoutMetricsInterface {
            public array $trace = [];

            public function __construct(public float $domain)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                $this->trace[] = ['unit', $number, $unit, $vertical, $resolved];

                return match ($unit) {
                    '' => $number * ($vertical ? 16 : $this->domain),
                    'ch' => $number * $this->domain,
                    default => $resolved,
                };
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                $this->trace[] = ['constraint', $length, $property, $vertical, null === $font ? null : get_object_vars($font)];

                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $context = new RenderingContext(1000, 500, null, null, $metrics, new FontStyle('monospace', 16, 16), [], '', [], null, null, null, $unitless);
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#subject{box-sizing:border-box;'.$css.'}</style><div id="subject">'.$text.'</div>', $context);

        return [$session, $metrics];
    }
}
