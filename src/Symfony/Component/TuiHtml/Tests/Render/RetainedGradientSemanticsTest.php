<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\GradientParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedGradientSemanticsTest extends TestCase
{
    public function testOriginalColorStopsAndSingleCellMidpoint()
    {
        $gradient = $this->gradient('background-image', 'linear-gradient(90deg,#000000 0%,#ff0000 50%,#ffffff 100%)');
        $this->assertSame('#000000', $this->sampleHex($gradient, -160, 80));
        $this->assertSame('#800000', $this->sampleHex($gradient, 40, 80));
        $this->assertSame('#ff0000', $this->sampleHex($gradient, 80, 80));
        $this->assertSame('#ffffff', $this->sampleHex($gradient, 320, 80));
        $this->assertSame('#ff0000', $this->cellHex($this->gradient('background-image', 'linear-gradient(90deg,#000000 0%,#ff0000 50%,#ffffff 100%)', 1, 1), 0, 0));
    }

    public function testOriginalDirectionsUsePhysicalCellCenters()
    {
        $right = $this->gradient('background-image', 'linear-gradient(90deg,#000000,#ffffff)', 10, 3);
        $this->assertLessThan($this->channel($this->cellHex($right, 9, 0)), $this->channel($this->cellHex($right, 0, 0)));
        $this->assertSame($this->cellHex($right, 4, 0), $this->cellHex($right, 4, 2));
        $bottom = $this->gradient('background-image', 'linear-gradient(180deg,#000000,#ffffff)', 10, 3);
        $this->assertLessThan($this->channel($this->cellHex($bottom, 0, 2)), $this->channel($this->cellHex($bottom, 0, 0)));
        $radial = $this->gradient('background-image', 'radial-gradient(#000000,#ffffff)', 10, 5);
        $this->assertLessThan($this->channel($this->cellHex($radial, 0, 0)), $this->channel($this->cellHex($radial, 5, 2)));
    }

    public function testOriginalRepeatingStripesConicQuartersAndStopResolution()
    {
        $stripes = $this->gradient('background-image', 'repeating-linear-gradient(90deg,#000000 0 2ch,#ffffff 2ch 4ch)', 8, 1);
        $this->assertSame('#000000#000000#ffffff#ffffff#000000#000000#ffffff#ffffff', implode('', \array_map(fn (int $column): ?string => $this->cellHex($stripes, $column, 0), range(0, 7))));
        $quarters = $this->gradient('background-image', 'conic-gradient(from 90deg,#ffffff 0 25%,#000000 25% 50%,#ffffff 50% 75%,#000000 75% 100%)', 4, 2);
        $this->assertSame('#ffffff', $this->cellHex($quarters, 0, 0));
        $this->assertSame('#000000', $this->cellHex($quarters, 3, 0));
        $this->assertSame('#000000', $this->cellHex($quarters, 0, 1));
        $this->assertSame('#ffffff', $this->cellHex($quarters, 3, 1));
        $black = ColorValue::parse('#000000');
        $white = ColorValue::parse('#ffffff');
        $this->assertSame([0.0, 0.25, 0.625, 1.0], array_column(GradientGeometry::resolve([[$black, null, 0.0], [$white, 0.0, 2.0], [$black, null, 0.0], [$white, null, 0.0]], 8.0), 1));
    }

    public function testOriginalRadialExtentsKeepTheCellAspectRatio()
    {
        $closest = $this->gradient('background-image', 'radial-gradient(circle closest-side at 5ch 50%,#ffffff,#000000)', 20, 5);
        $this->assertSame(0, $this->channel($this->cellHex($closest, 0, 0)));
        $this->assertGreaterThan(200, $this->channel($this->cellHex($closest, 4, 2)));
        $this->assertSame(0, $this->channel($this->cellHex($closest, 15, 2)));
        $farthest = $this->gradient('background-image', 'radial-gradient(circle farthest-corner at 5ch 50%,#ffffff,#000000)', 20, 5);
        $this->assertGreaterThan(0, $this->channel($this->cellHex($farthest, 15, 2)));
    }

    public function testOriginalParserInputsReachResolvedPortableGeometry()
    {
        $parse = static fn (string $value): ?array => GradientParser::parse($value, static fn (string $length): ?float => null);
        $gradient = $this->gradient('background-image', 'linear-gradient(to right, #000000, #ff0000 20%, #ffffff)');
        $this->assertSame(90.0, $parse('linear-gradient(to right, #000000, #ff0000 20%, #ffffff)')['angle']);
        $this->assertSame([1.0, 0.0], $gradient['gradient']['direction']);
        $this->assertSame([0.0, 0.2, 1.0], array_column($gradient['gradient']['stops'], 1));
        $corner = $this->gradient('background', 'linear-gradient(to top right, red, blue)');
        $this->assertSame(45.0, $parse('linear-gradient(to top right, red, blue)')['angle']);
        $this->assertEqualsWithDelta([sin(deg2rad(45)), -cos(deg2rad(45))], $corner['gradient']['direction'], 0.000001);
        $this->assertSame(180.0, $parse('linear-gradient(0.5turn, red, blue)')['angle']);
        $this->assertSame([0.0, 1.0], $this->gradient('background', 'linear-gradient(0.5turn, red, blue)')['gradient']['direction']);
        $this->assertSame([0.0, 0.25, 0.5, 0.75, 1.0], array_column($this->gradient('background-image', 'linear-gradient(red, orange, yellow, green, blue)')['gradient']['stops'], 1));
        $this->assertSame([0.0, 0.5, 0.5, 1.0], array_column($this->gradient('background-image', 'linear-gradient(red 0 50%, blue 30%, green)')['gradient']['stops'], 1));
        $this->assertSame('radial', $this->gradient('background-image', 'radial-gradient(circle at center, red, blue)')['gradient']['kind']);
        $result = $this->renderProperty('background', '#123456 linear-gradient(red, blue)');
        $rectangles = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'rectangle' === $op['type']));
        $this->assertSame('#123456', $rectangles[0]['color']);
        $repeating = $this->gradient('background', 'repeating-linear-gradient(45deg, red 0 2ch, blue 2ch 4ch)');
        $this->assertTrue($repeating['gradient']['repeating']);
        $conic = $this->gradient('background-image', 'conic-gradient(from 0.25turn at 10% 20%, red, blue 90deg, green)');
        $this->assertSame(['conic', 90.0], [$conic['gradient']['kind'], $conic['gradient']['from']]);
        $this->assertSame([0.0, 0.25, 1.0], array_column($conic['gradient']['stops'], 1));
        $this->assertTrue($this->gradient('background-image', 'repeating-radial-gradient(red, blue 2ch)')['gradient']['repeating']);
        $this->assertSame([], $this->gradientOperations('background-image', 'conic-gradient(red 2ch, blue)'));
        $spot = $this->gradient('background-image', 'radial-gradient(circle closest-side at 20% 50%, red, blue)');
        $parsedSpot = $parse('radial-gradient(circle closest-side at 20% 50%, red, blue)');
        $this->assertSame([true, 'closest-side'], [$parsedSpot['circle'], $parsedSpot['extent']]);
        $this->assertSame([32.0, 32.0], $spot['gradient']['radii']);
        $this->assertSame([32.0, 80.0], $spot['gradient']['center']);
        $this->assertSame([32.0, 80.0], $this->gradient('background-image', 'radial-gradient(4ch 50%, red, blue)')['gradient']['radii']);
        $circle = $this->gradient('background-image', 'radial-gradient(3ch, red, blue)');
        $this->assertSame([24.0, 24.0], $circle['gradient']['radii']);
        $this->assertSame([], $this->gradientOperations('background-image', 'radial-gradient(closest-side 3ch, red, blue)'));
        $this->assertSame([], $this->gradientOperations('background-image', 'conic-gradient(at nowhere, red, blue)'));
        $this->assertSame([40.0, 80.0], $this->gradient('background-image', 'conic-gradient(from 90deg at 25% 50%, red, blue)')['gradient']['center']);
        $this->assertSame([], $this->gradientOperations('background-image', 'linear-gradient(to nowhere, red)'));
        $this->assertSame([], $this->gradientOperations('background-image', 'url(a.png)'));
        $plain = $this->gradient('background-image', 'linear-gradient(red, blue)', 2, 1);
        $normal = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext());
        $forced = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(ColorScheme::Dark, Density::Regular, false, true));
        $this->assertNotSame($normal->render(new DisplayList([$plain]), 2, 1), $forced->render(new DisplayList([$plain]), 2, 1));
        $this->assertStringNotContainsString('48;2;', implode('', $forced->render(new DisplayList([$plain]), 2, 1)));
    }

    public function testOriginalPremultipliedStopsUseTheActualBackdrop()
    {
        $gradient = $this->gradient('background-image', 'linear-gradient(90deg,#ff0000,transparent)', 11, 1);
        $this->assertSame('#ff8080', $this->cellHex($gradient, 5, 0, '#ffffff'));
        $this->assertSame('#800000', $this->cellHex($gradient, 5, 0));
        $this->assertSame('#800080', $this->cellHex($gradient, 5, 0, '#0000ff'));
        $transparent = $this->gradient('background-image', 'linear-gradient(90deg,#ff0000 0 50%,#ff000000 50% 100%)', 10, 1);
        $this->assertNull($this->cellHex($transparent, 9, 0));
    }

    public function testOriginalFunctionalAndHexAlphaSurviveParsing()
    {
        $named = $this->gradient('background-image', 'linear-gradient(red, transparent)');
        $this->assertSame(0.0, $named['gradient']['stops'][1][0][1]);
        $functional = $this->gradient('background-image', 'linear-gradient(rgb(255 0 0 / .5) 1ch, blue)');
        $this->assertSame(0.5, $functional['gradient']['stops'][0][0][1]);
        $this->assertSame(8.0 / 160, $functional['gradient']['stops'][0][1]);
        $this->assertSame('#808080', $this->cellHex($this->gradient('background-image', 'linear-gradient(to right, #ffffff80, #ffffff80)', 2, 1), 0, 0));
    }

    public function testOriginalTransparentMidpointKeepsEachColorSpace()
    {
        foreach (['srgb', 'oklab', 'oklch'] as $space) {
            $gradient = $this->gradient('background-image', 'linear-gradient(to right in '.$space.', transparent, #ff0000)', 11, 1);
            $this->assertSame($space, $gradient['gradient']['space']);
            $this->assertSame('#ff8080', $this->cellHex($gradient, 5, 0, '#ffffff'), $space);
        }
    }

    public function testOriginalRepeatedSamplesIncludeBackdropAndBoxExtent()
    {
        $renderer = new DisplayListRenderer();
        $large = $this->gradient('background-image', 'linear-gradient(135deg,rgb(255 0 0 / .5),rgb(0 0 255 / .5))', 20, 10);
        $this->assertSame([.5, .5], \array_map(static fn (array $stop): float => $stop[0][1], $large['gradient']['stops']));
        $this->assertNotSame($this->cellHex($large, 5, 5, '#000000', $renderer), $this->cellHex($large, 5, 5, '#ffffff', $renderer));
        $small = $this->gradient('background-image', 'linear-gradient(135deg,rgb(255 0 0 / .5),rgb(0 0 255 / .5))', 4, 2);
        $this->assertNotSame($this->cellHex($large, 0, 0, null, $renderer), $this->cellHex($small, 0, 0, null, $renderer));
        $this->assertSame($this->cellHex($large, 3, 7, '#00ff00', $renderer), $this->cellHex($large, 3, 7, '#00ff00', $renderer));
    }

    private function renderProperty(string $property, string $value, int $columns = 20, int $rows = 10): \Symfony\Component\HtmlRenderer\RenderingResult
    {
        $width = $columns * 8;
        $height = $rows * 16;
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#box{width:'.$width.'px;height:'.$height.'px;'.$property.':'.$value.'}</style><div id="box"></div>';

        return (new HtmlRenderer())->render($html, new RenderingContext($width, $height, null, null, null, null, [], ''));
    }

    private function gradientOperations(string $property, string $value, int $columns = 20, int $rows = 10): array
    {
        return array_values(array_filter($this->renderProperty($property, $value, $columns, $rows)->getDisplayList()->getOperations(), static fn (array $op): bool => 'gradient' === $op['type']));
    }

    private function gradient(string $property, string $value, int $columns = 20, int $rows = 10): array
    {
        $operations = $this->gradientOperations($property, $value, $columns, $rows);
        $this->assertCount(1, $operations, $property.':'.$value);

        return $operations[0];
    }

    private function sampleHex(array $operation, float $x, float $y): string
    {
        [$rgb, $alpha] = GradientGeometry::sample($operation['gradient'], $x, $y);
        $this->assertSame(1.0, $alpha);

        return TerminalColor::fromSrgb($rgb)->toHex();
    }

    private function cellHex(array $operation, int $column, int $row, ?string $under = null, ?DisplayListRenderer $renderer = null): ?string
    {
        $columns = (int) ($operation['width'] / 8);
        $rows = (int) ($operation['height'] / 16);
        $operations = null === $under ? [] : [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => $operation['width'], 'height' => $operation['height'], 'color' => $under]];
        $operations[] = $operation;
        $lines = ($renderer ?? new DisplayListRenderer())->render(new DisplayList($operations), $columns, $rows);
        $screen = new ScreenBuffer($columns, $rows);
        $screen->write(implode("\r\n", $lines));
        $style = $screen->getCells()[$row][$column]['style'];

        return preg_match('/(?:\[|;)48;2;(\d+);(\d+);(\d+)(?:;|m)/', $style, $matches) ? \sprintf('#%02x%02x%02x', $matches[1], $matches[2], $matches[3]) : null;
    }

    private function channel(?string $color): int
    {
        $this->assertNotNull($color);

        return hexdec(substr($color, 1, 2));
    }
}
