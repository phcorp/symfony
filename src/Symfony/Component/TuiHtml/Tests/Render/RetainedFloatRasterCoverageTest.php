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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFloatRasterCoverageTest extends TestCase
{
    #[RequiresPhpExtension('gd')]
    #[DataProvider('scenes')]
    public function testOnlyVisibleRasterOrBackgroundInkCoversTheBorder(Density $density, string $scene, string $template, string $png, bool $opaque)
    {
        $html = \sprintf($template, $png);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $output = $terminal->consumeOutput();
            $screen = new ScreenBuffer(20, 8);
            $screen->write($output);
            $bottom = implode('', array_column($screen->getCells()[2], 'char'));
            $largeImage = $opaque && \in_array($scene, ['image', 'image-margin'], true);
            $background = 'container-background' === $scene;
            $middle = $largeImage ? str_repeat('▀', 6).str_repeat('─', 12) : ($background ? str_repeat(' ', 6).str_repeat('─', 12) : str_repeat('─', 18));
            $this->assertSame('└'.$middle.'┘', $bottom);
            $cells = TerminalCellSnapshot::normalize($output, 20, 8);
            for ($row = 0; $row < 8; ++$row) {
                $red = array_keys(array_filter($cells[$row] ?? [], static fn (array $cell): bool => [255, 0, 0] === $cell[1] || [255, 0, 0] === $cell[2]));
                $expected = ($largeImage || $background) && $row >= 1 && $row <= 4 ? range(1, 6) : ($opaque && 'span' !== $scene && 1 === $row ? [1, 2] : []);
                $this->assertSame($expected, $red, 'Raster coverage on row '.$row);
            }
            $images = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'image' === $operation['type']));
            if ('span' === $scene) {
                $this->assertSame([], $images);
            } else {
                $this->assertCount(1, $images);
                $bytes = base64_decode(explode(',', $png, 2)[1], true);
                $this->assertSame($bytes, $images[0]['data']);
                $image = imagecreatefromstring($images[0]['data']);
                $this->assertInstanceOf(\GdImage::class, $image);
                $pixel = imagecolorsforindex($image, imagecolorat($image, 0, 0));
                $this->assertSame([255, 0, 0, $opaque ? 0 : 64], array_values($pixel));
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        $original = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $opaque = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4z8AAAAMBAQCc479ZAAAAAElFTkSuQmCC';
        $templates = [
            'image' => '<style>p { margin: 0 }</style><div><div style="border: 1px solid"><img src="%s" style="float: left; width: 6ch; height: 4"><p>In a box,</p></div><p>after</p></div>',
            'span' => '<style>p { margin: 0 }</style><div><div style="border: 1px solid"><span style="float: left; width: 6ch; height: 4">IMG</span><p>In a box,</p></div><p>after</p></div>',
            'image-margin' => '<style>p { margin: 0 }</style><div><div style="border: 1px solid"><img src="%s" style="float: left; width: 6ch; height: 4; margin-right: 2ch; margin-bottom: 1"><p>In a box,</p></div><p>after</p></div>',
            'container' => '<style>p { margin: 0 }</style><div><div style="border: 1px solid"><div style="float: left; width: 6ch; height: 4"><img src="%s" style="width: 2ch; height: 1"></div><p>In a box,</p></div><p>after</p></div>',
            'container-margin' => '<style>p { margin: 0 }</style><div><div style="border: 1px solid"><div style="float: left; width: 3ch; height: 4; margin-right: 3ch"><img src="%s" style="width: 2ch; height: 1"></div><p>In a box,</p></div><p>after</p></div>',
            'container-background' => '<style>p { margin: 0 }</style><div><div style="border: 1px solid"><div style="float: left; width: 6ch; height: 4; background:red"><img src="%s" style="width: 2ch; height: 1"></div><p>In a box,</p></div><p>after</p></div>',
        ];
        foreach (['spacious' => Density::Regular, 'condensed' => Density::Condensed] as $label => $density) {
            foreach (['original' => $original, 'opaque' => $opaque] as $alpha => $png) {
                foreach ($templates as $scene => $template) {
                    yield $label.' '.$alpha.' '.$scene => [$density, $scene, $template, $png, 'opaque' === $alpha];
                }
            }
        }
    }
}
