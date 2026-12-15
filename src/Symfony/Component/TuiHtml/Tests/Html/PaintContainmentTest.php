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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class PaintContainmentTest extends TestCase
{
    private const PAGE = '<style>p { margin: 0 } .b { height: 2; border: 1px solid; width: 20ch; box-sizing: content-box; %s }</style><div class="b"><p>one</p><p>two</p><p>three overflowing</p><p>four overflowing</p></div><p>after</p><p>second</p>';

    #[DataProvider('profiles')]
    public function testPaintContainedContentsDoNotOverwriteTheBorderOrFollowingRows(string $contain, Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build(\sprintf(self::PAGE, 'contain:'.$contain));
        $view->getRoot()->setMediaContext(new MediaContext(40, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(40, 10);
            $screen->write($terminal->consumeOutput());
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", $screen->getScreen())), static fn (string $line): bool => '' !== $line));
            self::assertSame([
                '┌────────────────────┐',
                '│one                 │',
                '│two                 │',
                '└────────────────────┘',
                'after',
                'second',
            ], $lines);
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach (['paint', 'layout paint', 'content', 'strict'] as $contain) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([1, 2] as $scale) {
                    yield $contain.' '.$density->value.' '.$scale => [$contain, $density, $scale];
                }
            }
        }
    }
}
