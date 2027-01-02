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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LayoutMetricsTest extends TestCase
{
    public function testExplicitDeviceConstraintsApplyDuringLayoutAndKeepMathFactorsScalar()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public array $axes = [];

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return '' === $unit ? $number * 10 : $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                $this->axes[$property] = $vertical;

                return 'width' === $property ? floor($length) : ('height' === $property ? ceil($length) : $length);
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), $metrics);
        $box = new Box(null, 'block', ['width' => 'calc(5.25px * 2)', 'height' => '5.5px']);
        $fragment = $engine->layout($box, 100, 100);
        $this->assertSame(10.0, $fragment->bounds->width);
        $this->assertSame(6.0, $fragment->bounds->height);
        $this->assertFalse($metrics->axes['width']);
        $this->assertTrue($metrics->axes['height']);
        $fragment = $engine->layout(new Box(null, 'block', ['width' => '2']), 100, 100);
        $this->assertSame(20.0, $fragment->bounds->width);
    }

    public function testFinalFlexSharesUseExplicitDistributionContract()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public int $distributions = 0;

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                ++$this->distributions;
                $given = 0.0;
                $out = [];
                foreach ($lengths as $length) {
                    $out[] = round($given + $length) - round($given);
                    $given += $length;
                }

                return $out;
            }
        };
        $box = new Box(null, 'flex', [], [new Box(null, 'block', ['flex-grow' => '1']), new Box(null, 'block', ['flex-grow' => '2'])]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout($box, 10, 100);
        $this->assertSame(3.0, $fragment->children[0]->bounds->width);
        $this->assertSame(7.0, $fragment->children[1]->bounds->width);
        $this->assertGreaterThan(0, $metrics->distributions);
    }

    public function testLengthResolutionKeepsAxesAndPropertiesDistinctAndRefreshesBetweenLayouts()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public float $unit = 2.0;

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved + (0.0 === $number ? $this->unit : 0);
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $length + match ($property) {
                    'width' => $this->unit, 'height' => $this->unit * 2, default => 0.0,
                };
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), $metrics);
        $box = new Box(null, 'block', ['width' => '10px', 'height' => '10px', 'box-sizing' => 'border-box', 'padding' => '0']);
        $first = $engine->layout($box, 100, 100);
        $this->assertSame(2.0, $first->bounds->x);
        $this->assertSame(12.0, $first->bounds->width);
        $this->assertSame(14.0, $first->bounds->height);
        $metrics->unit = 3.0;
        $second = $engine->layout($box, 100, 100);
        $this->assertSame(3.0, $second->bounds->x);
        $this->assertSame(13.0, $second->bounds->width);
        $this->assertSame(16.0, $second->bounds->height);
    }

    public function testTheBordersOfASizedBrokenImageHaveTheirOwnPurpose()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $vertical && str_starts_with($property, 'broken-image-border-') ? 0.0 : $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $html = '<style>img,div{border:1px solid}</style><img id="image" alt="alt" width="20" height="20"><div id="block" style="width:20px;height:20px"></div>';
        foreach ([[null, 22.0], [$metrics, 20.0]] as [$layoutMetrics, $height]) {
            $session = (new HtmlRenderer())->createSession($html, new RenderingContext(200, 100, null, null, $layoutMetrics));
            $result = $session->render();
            $this->assertSame([22.0, $height], [$result->getBounds($session->getDocument()->getElementById('image'))[0]->width, $result->getBounds($session->getDocument()->getElementById('image'))[0]->height]);
            $this->assertSame(22.0, $result->getBounds($session->getDocument()->getElementById('block'))[0]->height);
        }
    }

    public function testThePartsOfACutInlineBoxKeepTheMarginsTheMetricsResolve()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return 'px' === $unit ? 2 * $resolved : $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        // Each part of a box cut at its words takes the margins of its sides once, at the length the metrics give them
        $html = '<style>body{margin:0;font:16px/20px monospace}p{margin:0}i{margin:0 3px 0 5px}</style><p><span id="a">a</span><i><span id="v">v</span></i><span id="b">b</span></p><p style="width:30px"><span id="c">c</span><i><span id="w">ww</span> <span id="x">xx</span></i><span id="d">d</span></p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(200, 100, null, null, $metrics));
        $result = $session->render();
        $bounds = static fn (string $id) => $result->getBounds($session->getDocument()->getElementById($id))[0];
        $this->assertSame([10.0, 6.0], [$bounds('v')->x - $bounds('a')->x - $bounds('a')->width, $bounds('b')->x - $bounds('v')->x - $bounds('v')->width]);
        $this->assertSame([10.0, 6.0], [$bounds('w')->x - $bounds('c')->x - $bounds('c')->width, $bounds('d')->x - $bounds('x')->x - $bounds('x')->width]);
        $this->assertGreaterThan($bounds('w')->y, $bounds('x')->y);
    }
}
