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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ShrinkTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testZeroKeepsTheIntrinsicWidth(Density $density, int $scale)
    {
        [$a, $b] = $this->widths($density, $scale, 20, [0, 1], ['keep this width', 'this one gives way']);
        $this->assertSame([15, 5], [$a, $b]);
    }

    #[DataProvider('profiles')]
    public function testAutomaticMinimumsCanPreventWeightedShrink(Density $density, int $scale)
    {
        $this->assertSame([10, 10], $this->widths($density, $scale, 16, [3, 1], ['aaaaaaaaaa', 'bbbbbbbbbb']));
    }

    #[DataProvider('profiles')]
    public function testUnbreakableWordsKeepBothIntrinsicWidths(Density $density, int $scale)
    {
        $this->assertSame([10, 10], $this->widths($density, $scale, 17, [1, 2], ['aaaaaaaaaa', 'bbbbbbbbbb']));
        $this->assertSame([10, 10], $this->widths($density, $scale, 17, [2, 1], ['aaaaaaaaaa', 'bbbbbbbbbb']));
    }

    #[DataProvider('profiles')]
    public function testAutomaticMinimumsAlsoBoundFractionalFactors(Density $density, int $scale)
    {
        $this->assertSame([20, 20], $this->widths($density, $scale, 30, [1, 0.5], ['aaaaaaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbb']));
        $this->assertSame([20, 20], $this->widths($density, $scale, 30, [0.4, 0.2], ['aaaaaaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbb']), 'Automatic minimums remain active.');
    }

    #[DataProvider('profiles')]
    public function testZeroShrinkDoesNotDiscardIntrinsicWidths(Density $density, int $scale)
    {
        $this->assertSame(20, array_sum($this->widths($density, $scale, 10, [0, 0], ['aaaaaaaaaa', 'bbbbbbbbbb'])));
    }

    #[DataProvider('profiles')]
    public function testExplicitAndAutomaticMinimumsCanOverflowTheRow(Density $density, int $scale)
    {
        $this->assertSame([10, 10], $this->widths($density, $scale, 12, [1, 1], ['aaaaaaaaaa', 'bbbbbbbbbb']));
        $this->assertSame([9, 10], $this->widths($density, $scale, 12, [1, 1], ['aaaaaaaaaa', 'bbbbbbbbbb'], [9]));
    }

    #[DataProvider('profiles')]
    public function testAutomaticMinimumsKeepWordsEvenWhenTheyOverflow(Density $density, int $scale)
    {
        $this->assertSame([6, 15], $this->widths($density, $scale, 21, [1, 1], ['Volume', 'a long text that gives way']));
        $this->assertSame([6, 6], $this->widths($density, $scale, 7, [1, 1], ['Volume', 'abcdef']), 'Automatic minimums preserve the unbreakable words.');
    }

    #[DataProvider('profiles')]
    public function testMinimumWidthWidensANarrowItem(Density $density, int $scale)
    {
        $this->assertSame([5, 1], $this->widths($density, $scale, 20, [1, 1], ['a', 'b'], [5]));
    }

    #[DataProvider('profiles')]
    public function testConflictingMinimumsArePreserved(Density $density, int $scale)
    {
        $this->assertSame(16, array_sum($this->widths($density, $scale, 10, [1, 1], ['aaaaaaaaaa', 'bbbbbbbbbb'], [8, 8])));
    }

    #[DataProvider('explicitMinimums')]
    public function testExplicitMinimumsRetainWeightedShrinkAndWordBreaking(array $case, Density $density, int $scale)
    {
        self::assertSame($case['expectedCells'], $this->widths($density, $scale, $case['columns'], $case['shrinks'], $case['texts'], $case['minimums'], true));
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    public static function explicitMinimums(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FlexShrinkMinimumCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            if (!$case['original']) {
                foreach (self::profiles() as $label => [$density, $scale]) {
                    yield $case['index'].' '.$label => [$case, $density, $scale];
                }
            }
        }
    }

    private function widths(Density $density, int $scale, int $columns, array $shrinks, array $texts, array $minimums = [], bool $breakWords = false): array
    {
        $html = '<div id="row" style="display:flex">';
        foreach ($texts as $index => $text) {
            $html .= '<div style="flex:0 '.$shrinks[$index].' auto'.(isset($minimums[$index]) ? ';min-width:'.$minimums[$index].'ch' : '').($breakWords ? ';overflow-wrap:anywhere' : '').'">'.htmlspecialchars($text).'</div>';
        }
        $view = new HtmlBuilder()->build($html.'</div>');
        $view->getRoot()->setMediaContext(new MediaContext($columns, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $tui = new Tui(null, new VirtualTerminal($columns, 10));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            $widths = [];
            foreach ($view->getDocument()->querySelectorAll('#row > div') as $element) {
                $width = $result->getBounds($element)[0]->width;
                self::assertSame(0.0, fmod($width, 8 * $scale));
                $widths[] = (int) ($width / (8 * $scale));
            }
            self::assertSame($source, $view->getDocument()->saveHtml());

            return $widths;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
