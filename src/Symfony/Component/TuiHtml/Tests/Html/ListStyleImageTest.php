<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class ListStyleImageTest extends TestCase
{
    public function testTheImageIsTheMarker()
    {
        [$lines, $output] = $this->render('<ul style="list-style-image: url('.self::png(16, 16).')"><li>one</li><li style="list-style-image: none">two</li></ul>');
        $this->assertSame(['▀▀ one', ' • two'], $lines, 'A square image: two columns a row tall, 7px (a column) from the text like Chrome; the bullet ends where the image marker does.');
        $this->assertMatchesRegularExpression('/\e\[(?:0;)?38;2;255;0;0;48;2;0;0;255m▀/', $output, 'Its top half red, its bottom half blue.');
    }

    public function testItsWidthFollowsItsProportions()
    {
        $this->assertSame(['▀▀▀▀▀▀▀▀ wide', '       ▀ tall'], $this->render('<ul><li style="list-style-image: url('.self::png(64, 16).')">wide</li><li style="list-style: url('.self::png(8, 16).') square">tall</li></ul>')[0], 'Its size in pixels like Chrome, 64px and 8px: 8 columns and 1, from the shorthand too.');
    }

    public function testTheTypeWhenTheImageIsNotDrawn()
    {
        $this->assertSame(['▪ missing'], $this->render('<ul style="list-style: square url(nope.png)"><li>missing</li></ul>')[0], 'Not loaded.');
        [$lines, $output] = $this->render('<ul style="list-style-image: linear-gradient(red, blue)"><li>gradient</li></ul>');
        $this->assertSame(['  gradient'], $lines, 'Drawn like Chrome: a square half the ascent tall, here one cell, 7px from the text.');
        $this->assertMatchesRegularExpression('/\e\[(?:0;)?48;2;128;0;128m /', $output, 'The gradient, red to blue, in its cell, which the marker fills: like Chrome, a marker that would rise above its item pushes it down.');
        $this->assertSame(['▀▀ inside'], $this->render('<ul style="list-style: inside url('.self::png(16, 16).')"><li>inside</li></ul>')[0], 'In the text, drawn like Chrome, 7px from the text.');
        // Like Chrome, the image stays the marker in forced colors (see RetainedForcedColorDeviceScenarioTest); the terminal paints no image in forced colors
        $this->assertSame(['   forced'], $this->render('<ul style="list-style-image: url('.self::png(16, 16).')"><li>forced</li></ul>', new MediaContext(\Symfony\Component\TuiHtml\Style\ColorScheme::Dark, \Symfony\Component\TuiHtml\Style\Density::Regular, false, true))[0]);
        $this->assertSame(['- custom'], $this->render('<style>li::marker { content: "- " }</style><ul style="list-style-image: url('.self::png(16, 16).')"><li>custom</li></ul>')[0], 'The content of ::marker first.');
    }

    public function testRightToLeftTheImageIsAtTheRight()
    {
        $this->assertSame(['          one ▀▀'], $this->render('<ul dir="rtl" style="list-style-image: url('.self::png(16, 16).')"><li>one</li></ul>', null, 16)[0]);
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, intdiv($height, 2) - 1, imagecolorallocate($image, 255, 0, 0) ?: 0);
        imagefilledrectangle($image, 0, intdiv($height, 2), $width - 1, $height - 1, imagecolorallocate($image, 0, 0, 255) ?: 0);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private function render(string $html, ?MediaContext $media = null, int $width = 20): array
    {
        $terminal = new VirtualTerminal($width, 6);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<style>ul { margin: 0; padding: 0 }</style>'.$html);
        if (null !== $media) {
            $view->getRoot()->setMediaContext($media);
        }
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $output = $terminal->consumeOutput();
        $buffer = new ScreenBuffer($width, 6);
        $buffer->write($output);

        return [array_values(array_filter(\array_map('rtrim', explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line)), $output];
    }
}
