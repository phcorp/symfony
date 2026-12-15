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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ListStyleImageFallbackTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testFailedImagesUseTheTypeAndExplicitContentKeepsPrecedence(Density $density, int $scale)
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $url) use (&$reads): string {
            $reads[] = $url;

            return 'not an image';
        });
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder(new RenderingContext(160, 96, null, $loader))->build('<style>ul { margin: 0; padding: 0 }</style><ul style="list-style: square url(nope.png)"><li id="item">missing</li></ul>');
        $view->getRoot()->setMediaContext(new MediaContext(20, 6)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $item = $view->getById('item');
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 6);
            $screen->write($terminal->consumeOutput());
            self::assertSame('▪ missing', rtrim(explode("\n", $screen->getScreen())[0]));
            self::assertSame(['nope.png'], $reads);
            self::assertSame($source, $view->getDocument()->saveHtml());
            $style = $view->getDocument()->createElement('style');
            $style->textContent = 'li::marker { content: "- " }';
            $view->getDocument()->head->appendChild($style);
            $view->getSession()->invalidate();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame('- missing', rtrim(explode("\n", $screen->getScreen())[0]));
            self::assertSame(['nope.png'], $reads);
            self::assertSame($item, $view->getById('item'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }
}
