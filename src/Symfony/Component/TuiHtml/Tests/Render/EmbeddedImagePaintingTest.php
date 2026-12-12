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
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class EmbeddedImagePaintingTest extends TestCase
{
    #[DataProvider('densities')]
    public function testImageContentUsesTheSameTerminalPainter(Density $density)
    {
        $image = imagecreatetruecolor(16, 16);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagepng($image);
        $url = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $view = (new HtmlBuilder())->build('<style>video,object,embed{display:block}</style><video id="v" poster="'.$url.'">video fallback</video><object id="o" data="'.$url.'" type="image/png">object fallback</object><object id="u" data="'.$url.'">untyped fallback</object><embed id="e" src="'.$url.'">');
        $view->getRoot()->setMediaContext((new MediaContext(20, 10))->withDensity($density));
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $source = $view->getDocument()->saveHtml();
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 10);
            $screen->write($terminal->getOutput());
            self::assertSame(['▀▀', '▀▀', '▀▀', '▀▀'], \array_slice(array_map('rtrim', explode("\n", $screen->getScreen())), 0, 4));
            $operations = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'image' === $operation['type']));
            self::assertCount(4, $operations);
            foreach (['v', 'o', 'u', 'e'] as $id) {
                $element = $view->querySelector('#'.$id);
                $bounds = $view->getSession()->render()->getBounds($element)[0];
                self::assertSame([16.0, 16.0], [$bounds->width, $bounds->height]);
                self::assertSame($element, $view->getDocument()->getElementById($id));
            }
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
