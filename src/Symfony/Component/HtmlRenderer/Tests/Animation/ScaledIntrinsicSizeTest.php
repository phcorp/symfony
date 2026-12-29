<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\SizeInterpolation;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ScaledIntrinsicSizeTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testResolvedIntrinsicLengthsAreConvertedOnce(float $scale, int $width, int $height, int $dpr, string $from, string $to, float $middle)
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/ScaledIntrinsicSizeNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $rects = array_column($reference['cases'], 'rects', 'name')[$from.' '.$to];
        $this->assertSame($middle, (float) $rects[0][3]);
        $metrics = new class($scale) implements LayoutMetricsInterface {
            public function __construct(private readonly float $scale)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved * $this->scale;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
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
        $html = '<!doctype html><style>#box{height:'.$from.';overflow:hidden;interpolate-size:allow-keywords;transition:height 1s linear}#box.open{height:'.$to.'}</style><div id="box"><div style="height:10.25px"></div><div style="height:20.5px"></div></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, $metrics, null, ['resolution' => $dpr], ''));
        $box = $session->getDocument()->getElementById('box');
        $first = $session->render();
        $this->assertSame((float) $from * $scale, $first->getBounds($box)[0]->height);
        $box->className = 'open';
        $this->assertSame((float) $from * $scale, $session->render()->getBounds($box)[0]->height);
        $session->advance(.5);
        $result = $session->render();
        $this->assertEqualsWithDelta($middle * $scale, $result->getBounds($box)[0]->height, 1e-9);
        $this->assertSame($box, $result->getDocument()->getElementById('box'));
        $this->assertTrue($session->isAnimating());
        if ('auto' === $to) {
            $session->advance(.5);
            $result = $session->render();
            $this->assertSame('auto', $result->getComputedStyle($box)['height']);
            $this->assertSame(30.75 * $scale, $result->getBounds($box)[0]->height);
            $this->assertFalse($session->isAnimating());
        }
    }

    public function testAnUnusableUnitScaleKeepsSpecifiedEndpoints()
    {
        foreach ([0.0, -1.0, \INF, \NAN] as $scale) {
            $this->assertSame(['0px', 'auto'], SizeInterpolation::ends('0px', 'auto', true, 30.75, static fn (): float => 0.0, 'px', $scale));
        }
    }

    public static function profiles(): iterable
    {
        foreach ([.5, 1.0, 1.25, 2.0] as $scale) {
            foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
                foreach ([1, 2] as $dpr) {
                    foreach ([['0px', 'auto', 15.375], ['4px', 'auto', 17.375], ['0px', 'calc-size(auto, size + 2px)', 16.375]] as [$from, $to, $middle]) {
                        yield $scale.' '.$width.' dpr'.$dpr.' '.$from.' '.$to => [$scale, $width, $height, $dpr, $from, $to, $middle];
                    }
                }
            }
        }
    }
}
