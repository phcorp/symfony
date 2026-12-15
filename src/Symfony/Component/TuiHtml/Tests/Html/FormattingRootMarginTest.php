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
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class FormattingRootMarginTest extends TestCase
{
    #[DataProvider('cases')]
    public function testCollapsedMarginsStayOutsideThePaintedParent(array $case, Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($case['html']);
        $view->getRoot()->setMediaContext(new MediaContext(20, 6)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $owner = $view->getSession()->render()->getBounds($view->getById('ref'))[0];
            $first = $case['rects'][0][1] / 16;
            $height = $case['rects'][0][3] / 16;
            self::assertEqualsWithDelta($first, $owner->y / (16 * $scale), 1e-12);
            self::assertEqualsWithDelta($height, $owner->height / (16 * $scale), 1e-12);
            $output = $terminal->getOutput();
            $cells = TerminalCellSnapshot::normalize($output, 20, 6, [229, 229, 229], [0, 0, 0]);
            for ($row = 0; $row < 6; ++$row) {
                $background = $row >= $first && $row < $first + $height ? [0, 0, 255] : [0, 0, 0];
                for ($column = 0; $column < 20; ++$column) {
                    self::assertSame($background, $cells[$row][$column][2] ?? [0, 0, 0], 'cell '.$row.':'.$column);
                }
            }
            $screen = new ScreenBuffer(20, 6);
            $screen->write($output);
            self::assertSame('next', rtrim(explode("\n", $screen->getScreen())[4]));
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function cases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FormattingRootMarginTerminalNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([1, 2] as $scale) {
                    yield $case['name'].' '.$density->value.' '.$scale => [$case, $density, $scale];
                }
            }
        }
    }
}
