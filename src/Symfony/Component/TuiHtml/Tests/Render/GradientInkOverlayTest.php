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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;

final class GradientInkOverlayTest extends TestCase
{
    public function testUniformTranslucentGradientShouldAlsoTintExistingInk()
    {
        $model = ['kind' => 'linear', 'repeating' => false, 'from' => 0., 'center' => [8., 8.], 'direction' => [1., 0.], 'radii' => [0., 0.], 'length' => 16., 'stops' => [[[[0., 0., 0.], .3], 0.], [[[0., 0., 0.], .3], 1.]], 'space' => 'srgb', 'hue' => 'shorter'];
        $lines = new DisplayListRenderer()->render(new DisplayList([['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'X', 'color' => '#e5e5e5'], ['type' => 'gradient', 'x' => 0, 'y' => 0, 'width' => 16, 'height' => 16, 'gradient' => $model]]), 2, 1);
        $screen = new ScreenBuffer(2, 1);
        $screen->write($lines[0]);
        $this->assertStringContainsString('38;2;160;160;160', $screen->getCells()[0][0]['style']);
    }

    public function testVariableAlphaAndColorUseTheirOwnContext()
    {
        foreach ([
            [[[[0., 0., 0.], 0.], 0.], [[[0., 0., 0.], 1.], 1.]],
            [[[[1., 0., 0.], .5], 0.], [[[0., 0., 1.], .5], 1.]],
        ] as $index => $stops) {
            $model = self::model($stops);
            $screen = new ScreenBuffer(2, 1);
            $screen->write(implode("\r\n", new DisplayListRenderer()->render(new DisplayList([
                ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 16, 'height' => 16, 'color' => '#0000ff'],
                ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'XX', 'color' => '#ffffff'],
                ['type' => 'gradient', 'x' => 0, 'y' => 0, 'width' => 16, 'height' => 16, 'gradient' => $model],
            ]), 2, 1)));
            $expected = 0 === $index ? ['38;2;191;191;191', '38;2;64;64;64'] : ['38;2;223;128;160', '38;2;160;128;223'];
            foreach ($expected as $column => $color) {
                $this->assertSame('X', $screen->getCells()[0][$column]['char']);
                $this->assertStringContainsString($color, $screen->getCells()[0][$column]['style']);
            }
        }
    }

    public function testUniformGradientMatchesSolidTintForStyledGraphemesAndClips()
    {
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => "Ae\u{301}界", 'color' => '#ffffff', 'font-weight' => 700, 'font-style' => 'italic', 'text-decoration-line' => 'underline', 'text-decoration-color' => '#00ff00', 'href' => 'https://example.com', 'link-id' => 'gradient'];
        $gradient = ['type' => 'gradient', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 16, 'gradient' => self::model([[[[1., 0., 0.], .5], 0.], [[[1., 0., 0.], .5], 1.]])];
        $rectangle = ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 16, 'color' => 'rgba(255, 0, 0, 0.5)'];
        foreach ([[], [['type' => 'push-clip', 'x' => 8, 'y' => 0, 'width' => 16, 'height' => 16]]] as $clip) {
            $prefix = [$text, ...$clip];
            $suffix = $clip ? [['type' => 'pop-clip']] : [];
            $renderer = new DisplayListRenderer();
            $this->assertSame($renderer->render(new DisplayList([...$prefix, $rectangle, ...$suffix]), 8, 2), $renderer->render(new DisplayList([...$prefix, $gradient, ...$suffix]), 8, 2));
        }
    }

    public function testWideGlyphUsesCenterSampleOnlyOnce()
    {
        $screen = new ScreenBuffer(2, 1);
        $screen->write(implode("\r\n", new DisplayListRenderer()->render(new DisplayList([
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => '界', 'color' => '#ffffff'],
            ['type' => 'gradient', 'x' => 0, 'y' => 0, 'width' => 16, 'height' => 16, 'gradient' => self::model([[[[0., 0., 0.], 0.], 0.], [[[0., 0., 0.], 1.], 1.]])],
        ]), 2, 1)));
        $this->assertSame('界', $screen->getCells()[0][0]['char']);
        $this->assertStringContainsString('38;2;64;64;64', $screen->getCells()[0][0]['style']);
    }

    public function testScaledInkAndCapabilityNegativeControls()
    {
        $gradient = ['type' => 'gradient', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 64, 'gradient' => self::model([[[[0., 0., 0.], .5], 0.], [[[0., 0., 0.], .5], 1.]])];
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'S', 'color' => '#ffffff', 'font-size' => 32];
        $media = new \Symfony\Component\TuiHtml\Style\MediaContext(\Symfony\Component\TuiHtml\Style\ColorScheme::Dark, \Symfony\Component\TuiHtml\Style\Density::Regular, false, false, false, null, false, 16777216, true);
        $renderer = new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $media);
        $this->assertSame($renderer->render(new DisplayList([$text, ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 64, 'color' => 'rgba(0, 0, 0, 0.5)']]), 8, 4), $renderer->render(new DisplayList([$text, $gradient]), 8, 4));
        $transparent = $gradient;
        $transparent['gradient']['stops'] = [[[[0., 0., 0.], 0.], 0.], [[[0., 0., 0.], 0.], 1.]];
        $this->assertSame($renderer->render(new DisplayList([$text]), 8, 4), $renderer->render(new DisplayList([$text, $transparent]), 8, 4));
        $forced = new \Symfony\Component\TuiHtml\Style\MediaContext(\Symfony\Component\TuiHtml\Style\ColorScheme::Dark, \Symfony\Component\TuiHtml\Style\Density::Regular, false, true);
        $renderer = new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $forced);
        $this->assertSame($renderer->render(new DisplayList([$text]), 8, 4), $renderer->render(new DisplayList([$text, $gradient]), 8, 4));
    }

    public function testOpaqueGradientKeepsItsExistingReplacementPolicy()
    {
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'Visible', 'color' => '#ffffff'];
        $model = self::model([[[[1., 0., 0.], 1.], 0.], [[[1., 0., 0.], 1.], 1.]]);
        $renderer = new DisplayListRenderer();
        $this->assertSame($renderer->render(new DisplayList([$text, ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 16, 'color' => '#ff0000']]), 8, 2), $renderer->render(new DisplayList([$text, ['type' => 'gradient', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 16, 'gradient' => $model]]), 8, 2));
    }

    private static function model(array $stops): array
    {
        return ['kind' => 'linear', 'repeating' => false, 'from' => 0., 'center' => [8., 8.], 'direction' => [1., 0.], 'radii' => [0., 0.], 'length' => 16., 'stops' => $stops, 'space' => 'srgb', 'hue' => 'shorter'];
    }
}
