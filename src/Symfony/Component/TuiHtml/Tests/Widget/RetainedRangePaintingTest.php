<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedRangePaintingTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalFourteenCellRangeKeepsItsTrackAndLabel(Density $density)
    {
        self::assertSame(['━━━━━●─────  5'], $this->renderValues(0, 10, 1, 5, [5], 14, $density));
    }

    #[DataProvider('provideDensities')]
    public function testOriginalDecimalValuesKeepTheTrackWidth(Density $density)
    {
        foreach ([[0, 1, 0.5], [-1, 1, 0.1]] as [$min, $max, $step]) {
            $values = [$min, $min + $step, ($min + $max) / 2 + $step, $max];
            $lines = $this->renderValues($min, $max, $step, null, $values, 20, $density);
            $widths = array_map(static fn (string $line): int => mb_strlen(rtrim(preg_replace('/[^━●─].*$/u', '', $line))), $lines);
            self::assertCount(1, array_unique($widths));
            self::assertGreaterThan(0, $widths[0]);
        }
    }

    #[DataProvider('provideDensities')]
    public function testOriginalNegativeMinimumDoesNotShortenTheTrack(Density $density)
    {
        $line = $this->renderValues(-1, 100, 1, 100, [100], 20, $density)[0];
        self::assertSame(' 100', mb_substr($line, -4));
        self::assertSame(16, mb_strlen(rtrim(preg_replace('/[^━●─].*$/u', '', $line))));
    }

    #[DataProvider('provideDensities')]
    public function testOriginalChangedValuesKeepRightAlignedLabels(Density $density)
    {
        self::assertSame(['━●────────────────   5', '━━━━━━━━━━━━━━●───  84', '━━━━━━━━━━━━━━━━━● 100'], $this->renderValues(0, 100, 1, 5, [5, 84, 100], 22, $density));
    }

    #[DataProvider('provideDensities')]
    public function testOriginalLastTrackCellSelectsTheMaximum(Density $density)
    {
        [$tui, $view, $terminal] = $this->mountRange(0, 100, 1, 5, 22, $density);
        $source = $view->getDocument()->saveHtml();
        try {
            $tui->start();
            $tui->processRender();
            $view->getRoot()->handlePointerGesture('down', 0, 17);
            self::assertSame('100', $view->getSession()->getValue($view->getById('r')));
            self::assertSame($view->getById('r'), $view->getSession()->getFocusedElement());
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function renderValues(float $min, float $max, float $step, ?float $initial, array $values, int $columns, Density $density): array
    {
        [$tui, $view, $terminal] = $this->mountRange($min, $max, $step, $initial, $columns, $density);
        $source = $view->getDocument()->saveHtml();
        $screen = new ScreenBuffer($columns, 3);
        $lines = [];
        try {
            $tui->start();
            foreach ($values as $value) {
                $view->getSession()->setValue($view->getById('r'), (string) $value);
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $lines[] = explode("\n", $screen->getScreen())[0];
                self::assertSame($source, $view->getDocument()->saveHtml());
            }

            return $lines;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mountRange(float $min, float $max, float $step, ?float $value, int $columns, Density $density): array
    {
        $html = '<input type="range" id="r" min="'.$min.'" max="'.$max.'" step="'.$step.'"'.(null === $value ? '' : ' value="'.$value.'"').' style="width:100%">';
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext((new MediaContext($columns, 3))->withDensity($density))->setDensity($density);
        $terminal = new VirtualTerminal($columns, 3);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);

        return [$tui, $view, $terminal];
    }
}
