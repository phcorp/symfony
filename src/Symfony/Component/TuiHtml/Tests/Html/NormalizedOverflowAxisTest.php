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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class NormalizedOverflowAxisTest extends TestCase
{
    #[DataProvider('provideHiddenVerticalAxes')]
    public function testAnImplicitHorizontalAxisScrollsWhenTheVerticalAxisIsHidden(string $overflow, Density $density)
    {
        $html = '<div style="'.$overflow.'; width: 10; border: 1px solid"><div style="width: 30">aaaa bbbb cccc dddd eeee ffff</div></div>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(50, 20, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $terminal = new VirtualTerminal(50, 20);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $box = $view->querySelector('body > div');
            $result = $view->getSession()->render();
            $style = $result->getComputedStyle($box);
            self::assertSame(['auto', 'hidden'], [$style['overflow-x'], $style['overflow-y']]);
            $scroll = $result->getScrollGeometry($box);
            self::assertTrue($scroll->horizontalBar);
            self::assertFalse($scroll->verticalBar);
            self::assertSame([240.0, 64.0, 16.0], [$scroll->content->width, $scroll->port->width, $scroll->port->height]);
            self::assertSame(64.0, $result->getBounds($box)[0]->height);
            $screen = new ScreenBuffer(50, 20);
            $screen->write($terminal->consumeOutput());
            self::assertSame(['┌────────┐', '│aaaa bbb│', '│━━──────│', '└────────┘'], array_map(rtrim(...), \array_slice(explode("\n", $screen->getScreen()), 0, 4)));
            self::assertSame($overflow.'; width: 10; border: 1px solid', $box->getAttribute('style'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideHiddenVerticalAxes(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->name.' longhand' => ['overflow-y: hidden', $density];
            yield $density->name.' shorthand' => ['overflow: visible hidden', $density];
        }
    }
}
