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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class InlineImageTrackingPolicyTest extends TestCase
{
    public function testTextOnlyTrackingKeepsTheNativeNoTrailingGapAtBothPhysicalDensities()
    {
        $html = '<style>p{margin:0}</style><p style="letter-spacing:1ch;color:#123456">ab cd</p>';
        foreach ([1, 2] as $density) {
            $metrics = new TerminalTextMeasurer(8 * $density, 16 * $density);
            $context = new RenderingContext(320 * $density, 160 * $density, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16 * $density));
            $view = (new HtmlBuilder($context, new HtmlRenderer(), $metrics))->build($html);
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, new CellSize(8 * $density, 16 * $density)));
            $source = $view->getDocument()->saveHtml();
            $lines = $view->getRoot()->render(new RenderContext(40, 10));
            $this->assertSame('a b   c d', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
            $texts = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
            $this->assertSame('ab cd', $texts[0]['text']);
            $this->assertSame(72.0 * $density, $texts[0]['width']);
            $this->assertSame(8.0 * $density, $texts[0]['letter-spacing']);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    public function testTheOriginalTrackedImageKeepsItsSourceAndDecodedCellColors()
    {
        $png = self::png();
        $html = '<style>p { margin: 0 }</style><p style="letter-spacing: 1ch">ab <a href="#"><img src="'.$png.'" alt="i"></a> cd</p>';
        $bytes = base64_decode(substr($png, 22));
        $decoded = imagecreatefromstring($bytes);
        $this->assertSame([255, 0, 0], [(imagecolorat($decoded, 0, 0) >> 16) & 255, (imagecolorat($decoded, 0, 0) >> 8) & 255, imagecolorat($decoded, 0, 0) & 255]);
        $this->assertSame([0, 0, 255], [(imagecolorat($decoded, 0, 15) >> 16) & 255, (imagecolorat($decoded, 0, 15) >> 8) & 255, imagecolorat($decoded, 0, 15) & 255]);
        foreach ([1, 2] as $density) {
            $metrics = new TerminalTextMeasurer(8 * $density, 16 * $density);
            $context = new RenderingContext(320 * $density, 160 * $density, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16 * $density));
            $view = (new HtmlBuilder($context, new HtmlRenderer(), $metrics))->build($html);
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, new CellSize(8 * $density, 16 * $density)));
            $owner = $view->querySelector('img');
            $source = $view->getDocument()->saveHtml();
            $lines = $view->getRoot()->render(new RenderContext(40, 10));
            $result = $view->getSession()->render();
            $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
            $this->assertCount(1, $images);
            $this->assertSame($bytes, $images[0]['data']);
            $this->assertSame([40.0 * $density, 0.0, 16.0 * $density, 16.0 * $density], [$images[0]['x'], $images[0]['y'], $images[0]['width'], $images[0]['height']]);
            $imageOwners = [];
            $walk = static function ($fragment) use (&$walk, &$imageOwners): void {
                if (null !== $fragment->image) {
                    $imageOwners[] = $fragment->node;
                }
                foreach ($fragment->children as $child) {
                    $walk($child);
                }
            };
            $walk($result->getLayout());
            $this->assertSame([$owner], $imageOwners);
            $buffer = new ScreenBuffer(40, 10);
            $buffer->write(implode("\r\n", $lines));
            foreach ([5, 6] as $column) {
                $this->assertSame('▀', $buffer->getCells()[0][$column]['char']);
                $this->assertStringContainsString('38;2;255;0;0', $buffer->getCells()[0][$column]['style']);
                $this->assertStringContainsString('48;2;0;0;255', $buffer->getCells()[0][$column]['style']);
            }
            $this->assertSame(2, substr_count(implode('', $lines), '▀'));
            $this->assertSame($owner, $view->querySelector('img'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
        $core = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'body,p{margin:0}'));
        $images = array_values(array_filter($core->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        $this->assertSame(48.0, $images[0]['x']);
        $this->assertSame($bytes, $images[0]['data']);
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(16, 16);
        imagefilledrectangle($image, 0, 0, 15, 7, imagecolorallocate($image, 255, 0, 0) ?: 0);
        imagefilledrectangle($image, 0, 8, 15, 15, imagecolorallocate($image, 0, 0, 255) ?: 0);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }
}
