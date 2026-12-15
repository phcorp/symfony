<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MediaDeviceProfileTest extends TestCase
{
    public function testProfileTypesAndValueOnlyFeaturesKeepTheirDeclaredSemantics()
    {
        $features = ['type' => ['screen', 'projection'], 'rendering-mode' => ['value' => 'dense'], 'prefers-color-scheme' => 'dark'];
        $context = new RenderingContext(200, 200, null, null, null, null, $features);
        $this->assertTrue(self::queryMatches('screen', $context));
        $this->assertTrue(self::queryMatches('projection', $context));
        $this->assertFalse(self::queryMatches('print', $context));
        $this->assertFalse(self::queryMatches('not projection', $context));
        $this->assertTrue(self::queryMatches('(rendering-mode:dense)', $context));
        $this->assertFalse(self::queryMatches('(rendering-mode)', $context));
        $this->assertFalse(self::queryMatches('(rendering-mode > dense)', $context));
        $this->assertFalse(self::queryMatches('(prefers-color-scheme > dark)', $context));
    }

    public function testViewportLengthsUseProfileAxesWithoutQuantizingQueryThresholds()
    {
        $context = new RenderingContext(200.25, 300.75, null, null, self::metrics());
        $this->assertTrue(self::queryMatches('(width:100.125px)', $context));
        $this->assertTrue(self::queryMatches('(height:100.25px)', $context));
        $this->assertFalse(self::queryMatches('(min-width:100.13px)', $context));
        $this->assertFalse(self::queryMatches('(min-height:100.26px)', $context));
    }

    public function testDefaultProfileRetainsFractionalCssPixelQueries()
    {
        $context = new RenderingContext(200.25, 300.75);
        $this->assertTrue(self::queryMatches('(width:200.25px) and (height:300.75px)', $context));
        $this->assertFalse(self::queryMatches('(width > 200.25px)', $context));
    }

    public function testContainerLengthsUseTheSameUnquantizedProfileAxes()
    {
        $context = new RenderingContext(500, 500, null, null, self::metrics());
        $html = '<!doctype html><style>main{container-type:size;width:100.125px;height:100.25px}#probe{--media-match:no}@container (width:100.125px) and (height:100.25px){#probe{--media-match:yes}}</style><main><p id="probe">X</p></main>';
        $result = new HtmlRenderer()->render($html, $context);
        $this->assertSame('yes', $result->getComputedStyle($result->getDocument()->getElementById('probe'))['--media-match']);
    }

    private static function queryMatches(string $query, RenderingContext $context): bool
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>#probe{--media-match:no}@media '.$query.'{#probe{--media-match:yes}}</style><p id="probe">X</p>', $context);

        return 'yes' === $result->getComputedStyle($result->getDocument()->getElementById('probe'))['--media-match'];
    }

    private static function metrics(): LayoutMetricsInterface
    {
        return new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved * ($vertical ? 3 : 2);
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return 'view-timeline-inset' === $property ? floor($length) : $length;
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
    }
}
