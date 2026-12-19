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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class WrapTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testChildrenThatDoNotFitGoToTheNextLine(Density $density, int $scale)
    {
        [$screen, $positions] = $this->render(12, ['aaaa', 'bbbb', 'cccc', 'dd'], 1, 1, $density, $scale);
        $this->assertSame(['aaaa bbbb', '', 'cccc dd'], $screen);
        $this->assertSame([[0, 0], [0, 5], [2, 0], [2, 5]], $positions);
    }

    #[DataProvider('profiles')]
    public function testEverythingOnOneLineIsARow(Density $density, int $scale)
    {
        [$screen] = $this->render(20, ['aaaa', 'bbbb'], 1, 3, $density, $scale);
        $this->assertSame(['aaaa bbbb'], $screen);
    }

    #[DataProvider('profiles')]
    public function testAChildWiderThanTheRowHasALineOfItsOwn(Density $density, int $scale)
    {
        [$screen, $positions] = $this->render(6, ['a', 'bbbbbbbbbb', 'c'], 1, 0, $density, $scale);
        $this->assertSame(['a', 'bbbbbb', 'bbbb', 'c'], $screen);
        $this->assertSame([[0, 0], [1, 0], [3, 0]], $positions);
    }

    #[DataProvider('profiles')]
    public function testNoWrapByDefault(Density $density, int $scale)
    {
        [$screen] = $this->render(12, ['aaaa', 'bbbb', 'cccc'], 1, null, $density, $scale);
        $this->assertSame(['aaaa bbb ccc', '     b   c'], $screen, 'The children shrink instead.');
    }

    #[DataProvider('nativeProfiles')]
    public function testStandaloneShrinkMatchesNativeFractionalWidths(array $scene, int $width, int $height, int $dpr)
    {
        $result = new HtmlRenderer()->render($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr * 96]));
        $row = $result->getBounds($result->getDocument()->getElementById('ref'))[0];
        $item = $result->getBounds($result->getDocument()->getElementById('item'))[0];
        $nativeRow = $scene['rects'][0];
        $nativeItem = $scene['rects'][1];
        $advance = $row->width / 12;
        $nativeAdvance = $nativeRow[2] / 12;
        self::assertEqualsWithDelta($nativeItem[2] / $nativeAdvance, $item->width / $advance, 0.002);
        self::assertEqualsWithDelta(($nativeItem[0] - $nativeRow[0]) / $nativeAdvance, ($item->x - $row->x) / $advance, 0.002);
        self::assertEqualsWithDelta(10 / 3, $item->width / $advance, 1e-12);
    }

    public static function nativeProfiles(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FlexShrinkNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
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

    private function render(int $columns, array $texts, int $gap, ?int $rowGap, Density $density, int $scale): array
    {
        $terminal = new VirtualTerminal($columns, 8);
        $tui = new Tui(null, $terminal);
        $html = '<div style="display:flex;column-gap:'.$gap.'ch;'.(null === $rowGap ? '' : 'flex-wrap:wrap;row-gap:'.$rowGap.'lh').'">';
        foreach ($texts as $index => $text) {
            $html .= '<div id="cell'.$index.'" style="flex:0 1 auto;min-width:0;overflow-wrap:anywhere">'.htmlspecialchars($text).'</div>';
        }
        $view = new HtmlBuilder()->build($html.'</div>');
        $view->getRoot()->setMediaContext(new MediaContext($columns, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer($columns, 8);
            $screen->write($terminal->getOutput());
            $lines = array_map(rtrim(...), explode("\n", $screen->getScreen()));
            while ($lines && '' === end($lines)) {
                array_pop($lines);
            }
            $result = $view->getSession()->render();
            $positions = [];
            foreach (array_keys($texts) as $index) {
                $rect = $result->getBounds($view->getById('cell'.$index))[0];
                $positions[] = [(int) ($rect->y / (16 * $scale)), (int) ($rect->x / (8 * $scale))];
            }
            self::assertSame($source, $view->getDocument()->saveHtml());

            return [$lines, $positions];
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
