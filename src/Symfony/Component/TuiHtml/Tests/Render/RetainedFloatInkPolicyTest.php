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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Content\CellDisplayList;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFloatInkPolicyTest extends TestCase
{
    #[DataProvider('densities')]
    public function testNativeStylesCoverBlankCellsOnlyWhenTheirInkIsVisible(Density $density)
    {
        $inputs = ["\x1b[38;5;44mx", "\x1b[38;2;4;7;9mx", "\x1b[44mx", "\x1b[7mx", "\x1b[4mx", "\x1b[53mx"];
        $paints = [];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(3, 1)->withDensity($density));
        foreach ($inputs as $input) {
            $native = new CellDisplayList()->convert([$input.'  '], 3, 1, Color::hex('#ffffff'), Color::named('default'));
            $operations = [['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'text' => 'abc', 'color' => '#ffffff'], ...$native->getOperations()];
            $screen = new ScreenBuffer(3, 1);
            $screen->write(implode("\r\n", $renderer->render(new DisplayList($operations), 3, 1)));
            $text = implode('', array_column($screen->getCells()[0], 'char'));
            self::assertContains($text, ['xbc', 'x  ']);
            $paints[] = 'x  ' === $text;
            foreach ($native as $operation) {
                foreach ($operation as $value) {
                    if (\is_string($value)) {
                        self::assertStringNotContainsString("\x1b", $value);
                    }
                }
            }
        }
        self::assertSame([false, false, true, true, true, true], $paints);
    }

    #[DataProvider('densities')]
    public function testRightAlignedTextKeepsItsPaintedNonbreakingSpacesBesideTheFloat(Density $density)
    {
        $html = '<div style="float: right; width: 3ch; height: 2">F</div><p style="margin: 0; text-align: right">ab <span style="background: red">cd&nbsp;&nbsp;</span></p>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(20, 4)->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $cells = TerminalCellSnapshot::normalize($terminal->consumeOutput(), 20, 4);
            $red = array_keys(array_filter($cells[0], static fn (array $cell): bool => [255, 0, 0] === $cell[2]));
            self::assertSame([12, 13, 14, 15], $red);
            self::assertSame('F', $cells[0][17][0]);
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
