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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPositionedStackingTest extends TestCase
{
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testANegativeZIndexInsideAStackingContextIsUnderItsContent(Density $density)
    {
        [, $view, $cells] = $this->mount($density, 30, 4, '<div id="card" style="position: absolute; top: 0; left: 0; width: 10ch; height: 2; background: #000080; z-index: 1"><p id="text">Card</p><div id="under" style="position: absolute; top: 0; left: 2; width: 6ch; height: 3; background: #800000; z-index: -1"></div></div>');
        self::assertSame('Card', implode('', array_column(\array_slice($cells[0], 0, 4), 0)));
        self::assertSame([[0, 0, 128], [0, 0, 128], [128, 0, 0], [128, 0, 0]], array_column(\array_slice($cells[0], 0, 4), 2));
        $below = array_intersect_key($cells[2], array_fill_keys(range(2, 7), true));
        self::assertSame(range(2, 7), array_keys($below));
        self::assertSame(array_fill(0, 6, [128, 0, 0]), array_column($below, 2));
        self::assertSame($view->getById('text'), $view->elementAt(0, 3));
        self::assertSame($view->getById('under'), $view->elementAt(2, 3));
    }

    #[DataProvider('densities')]
    public function testANegativeZIndexIsOverTheBackgroundOfItsContextInTheFlow(Density $density)
    {
        [, , $cells] = $this->mount($density, 20, 5, '<p>first</p><div style="isolation: isolate; background: #0000ff; height: 3"><p>Text over X</p><div style="position: absolute; top: 1; left: 5; width: 4ch; height: 2; background: #ff0000; z-index: -1"></div></div>');
        self::assertSame('over', implode('', array_column(\array_slice($cells[1], 5, 4), 0)));
        self::assertSame(array_fill(0, 4, [255, 0, 0]), array_column(\array_slice($cells[1], 5, 4), 2));
        self::assertSame(' X', implode('', array_column(\array_slice($cells[1], 9, 2), 0)));
        self::assertSame(array_fill(0, 2, [0, 0, 255]), array_column(\array_slice($cells[1], 9, 2), 2));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(Density $density, int $columns, int $rows, string $html): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext($columns, $rows)->withDensity($density));
        $this->mounted[] = [$tui, $view];
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $view, TerminalCellSnapshot::normalize($terminal->consumeOutput(), $columns, $rows, [229, 229, 229])];
    }
}
