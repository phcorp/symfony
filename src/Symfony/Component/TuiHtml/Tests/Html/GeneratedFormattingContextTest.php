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
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class GeneratedFormattingContextTest extends TestCase
{
    #[DataProvider('cases')]
    public function testGeneratedContainersKeepTheirContent(string $display, string $pseudo, Density $density, int $scale)
    {
        $inline = str_starts_with($display, 'inline-');
        $expected = 'before' === $pseudo ? ($inline ? ['-tabled'] : ['-', 'tabled']) : ($inline ? ['tabled-'] : ['tabled', '-']);
        $this->assertRendered($display, $pseudo, $density, $scale, '-', $expected);
    }

    #[DataProvider('cases')]
    public function testWhitespaceOnlyGeneratedContainersDoNotAddLinesOrColumns(string $display, string $pseudo, Density $density, int $scale)
    {
        foreach (['', ' '] as $content) {
            $this->assertRendered($display, $pseudo, $density, $scale, $content, ['tabled']);
        }
    }

    public static function cases(): iterable
    {
        foreach (['table', 'inline-table', 'flex', 'inline-flex', 'grid', 'inline-grid'] as $display) {
            foreach (['before', 'after'] as $pseudo) {
                foreach ([Density::Regular, Density::Condensed] as $density) {
                    foreach ([1, 2] as $scale) {
                        yield $display.' '.$pseudo.' '.$density->value.' '.$scale => [$display, $pseudo, $density, $scale];
                    }
                }
            }
        }
    }

    private function assertRendered(string $display, string $pseudo, Density $density, int $scale, string $content, array $expected): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>#owner::'.$pseudo.'{content:'.json_encode($content, \JSON_THROW_ON_ERROR).';display:'.$display.'}</style><div id="owner">tabled</div>');
        $view->getRoot()->setMediaContext(new MediaContext(20, 6)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 6);
            $screen->write($terminal->getOutput());
            $rows = array_map(rtrim(...), explode("\n", $screen->getScreen()));
            while ('' === end($rows)) {
                array_pop($rows);
            }
            self::assertSame($expected, $rows);
            self::assertSame((float) (\count($expected) * 16 * $scale), $view->getSession()->render()->getBounds($view->getById('owner'))[0]->height);
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
