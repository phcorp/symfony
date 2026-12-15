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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ViewportVariantsTest extends TestCase
{
    #[DataProvider('provideViewports')]
    public function testFixedViewportVariants(string $unit, float $width, float $height, int $density)
    {
        $base = match (substr($unit, 1)) {
            'vw' => $width,
            'vh' => $height,
            'vmin' => min($width, $height),
            'vmax' => max($width, $height),
            default => throw new \InvalidArgumentException('Unknown viewport unit.'),
        };
        $html = '<!doctype html><style>html,body{margin:0}#subject{width:12.5'.$unit.';height:calc(10'.$unit.' + 2px);font-size:5'.$unit.';line-height:1}</style><div id="subject">X</div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $density], ''));
        $subject = $result->getDocument()->getElementById('subject');
        $bounds = $result->getBounds($subject)[0];
        // Like Chrome, which truncates a size to its layout units of 1/64 pixel: 10vw + 2px is 78.796875px at 768px
        $this->assertEqualsWithDelta(floor($base / 8 * 64) / 64, $bounds->width, 0.000001);
        $this->assertEqualsWithDelta(floor(($base / 10 + 2) * 64) / 64, $bounds->height, 0.000001);
        $this->assertEqualsWithDelta($base / 20, (float) $result->getComputedStyle($subject)['font-size'], 0.000001);
        $this->assertTrue(new CssParser()->supports('(width: 1'.$unit.')'));
        $this->assertTrue(PropertySyntax::matches('<length>', '1'.$unit));
    }

    public function testFontMathAndDeviceReceivesTheOriginalUnit()
    {
        $metrics = new ViewportRecordingMetrics();
        $html = '<!doctype html><style>html,body{margin:0}main{font-size:calc(2svw + 1px)}#subject{width:12.5dvw;height:5lvh;font-size:inherit;line-height:1}</style><main><div id="subject">X</div></main>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(320, 640, null, null, $metrics, null, [], ''));
        $subject = $result->getDocument()->getElementById('subject');
        $this->assertEqualsWithDelta(7.4, (float) $result->getComputedStyle($subject)['font-size'], 0.000001);
        $this->assertContains([12.5, 'dvw', false, 40.0], $metrics->units);
        $this->assertContains([5.0, 'lvh', true, 32.0], $metrics->units);
    }

    public function testValidationKeepsUnknownUnitsAndFontDependentInitialsInvalid()
    {
        $parser = new CssParser();
        foreach (['1ssvw', '1dvvh', '1svfoo'] as $value) {
            $this->assertFalse($parser->supports('(width: '.$value.')'));
            $this->assertFalse(PropertySyntax::matches('<length>', $value));
        }
        foreach (['svw', 'lvh', 'dvmin', 'dvmax'] as $unit) {
            $this->assertTrue($parser->supports('(width: calc(1'.$unit.' + 2px))'));
            $this->assertTrue(PropertySyntax::matches('<length>', '1'.strtoupper($unit)));
        }
        $html = '<!doctype html><style>@property --size{syntax:"<length>";inherits:false;initial-value:1em}#subject{--size:red}</style><div id="subject"></div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(320, 640, null, null, null, null, [], ''));
        $this->assertSame('red', $result->getComputedStyle($result->getDocument()->getElementById('subject'))['--size']);
    }

    public static function provideViewports(): iterable
    {
        foreach (['s', 'l', 'd'] as $prefix) {
            foreach (['vw', 'vh', 'vmin', 'vmax'] as $axis) {
                foreach ([[320.0, 640.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
                    foreach ([1, 2] as $density) {
                        yield $prefix.$axis.'-'.$width.'-'.$density => [$prefix.$axis, $width, $height, $density];
                    }
                }
            }
        }
    }

    public function testRegisteredInitialAndResize()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>@property --size{syntax:"<length>";inherits:false;initial-value:10dvw}html,body{margin:0}#subject{--size:red;width:var(--size);height:10px}</style><div id="subject"></div>', new RenderingContext(320, 640, null, null, null, null, [], ''));
        $first = $session->render();
        $subject = $first->getDocument()->getElementById('subject');
        $this->assertSame(32.0, $first->getBounds($subject)[0]->width);
        $session->setContext(new RenderingContext(768, 1024, null, null, null, null, ['resolution' => 2], ''));
        // 10dvw is 76.8px, 76.796875px in Chrome's layout units of 1/64 pixel
        $this->assertEqualsWithDelta(76.796875, $session->render()->getBounds($subject)[0]->width, 0.000001);
    }
}

class ViewportRecordingMetrics implements LayoutMetricsInterface
{
    public array $units = [];

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        $this->units[] = [$number, $unit, $vertical, $resolved];

        return $resolved;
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
}
