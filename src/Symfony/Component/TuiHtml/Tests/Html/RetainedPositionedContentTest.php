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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPositionedContentTest extends TestCase
{
    private Density $density;
    private array $views = [];
    private array $tuis = [];

    #[DataProvider('provideDensities')]
    public function testANegativeZIndexIsOverTheBackgroundOfThePage(Density $density)
    {
        $this->density = $density;
        $terminal = new VirtualTerminal(30, 4);
        $tui = new Tui(null, $terminal);
        $this->tuis[] = $tui;
        $this->buildView('<style>body { background: #ffffff; color: #000000; margin: 0 }</style><div style="position: relative"><p>Page text</p><div style="position: absolute; top: 0; left: 0; width: 4ch; height: 1; background: #000080; z-index: -1"></div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $this->assertMatchesRegularExpression('/48;2;0;0;128m(?:\e\[[0-9;]*m)*Page/', $terminal->getOutput());
        $this->assertMatchesRegularExpression('/48;2;255;255;255m(?:\e\[[0-9;]*m)*text/', $terminal->getOutput());
    }

    #[DataProvider('provideDensities')]
    public function testAnAbsoluteChildBetweenFloatsDoesNotSizeAnAbsoluteElement(Density $density)
    {
        $this->density = $density;
        [, , $screen] = $this->mount('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><span style="float: left">ab</span><span style="position: absolute; top: 3; left: 0">long absolute text</span><span style="float: left">cd</span></div></div>');
        $this->assertSame('│ab cd│', rtrim($screen()[1]));
    }

    #[DataProvider('provideDensities')]
    public function testTheContentOfAnAbsoluteBoxOverItsBottomPaddingIsOnItsBackground(Density $density)
    {
        $this->density = $density;
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $this->tuis[] = $tui;
        $this->buildView('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; width: 10ch; height: 50%; padding-bottom: 1; background: blue"><p>one two three four</p></div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 10);
        $buffer->write($terminal->consumeOutput());
        $rows = explode("\n", $buffer->getStyledScreen());
        $this->assertStringContainsString('three', $rows[1]);
        $this->assertStringNotContainsString('49m', $rows[1], 'Its padding still in its box.');
    }

    #[DataProvider('provideDensities')]
    public function testAFloatClearingTheOtherSideStartsANewRowOfTheWidthOfAnAbsoluteElement(Density $density)
    {
        $this->density = $density;
        [, , $screen] = $this->mount('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><div style="float: right">A</div><div style="float: left; clear: right">B</div></div></div>');
        $this->assertSame(['┌─┐', '│A│', '│B│', '└─┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
    }

    #[DataProvider('provideDensities')]
    public function testAFloatClearingOneSideIsMeasuredBesideTheFloatsOfTheOther(Density $density)
    {
        $this->density = $density;
        [, , $screen] = $this->mount('<div style="position: relative; height: 5"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><div style="float: left">aa</div><div style="float: right; height: 2">R</div><div style="float: left; clear: left">bbbb</div></div></div>');
        $this->assertSame(['┌──────┐', '│aa   R│', '│bbbb  │', '└──────┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
    }

    #[DataProvider('provideBackgroundProfiles')]
    public function testPositionedOverflowKeepsTextButNotTheOwnersBackground(Density $density, int $colors, array $blue)
    {
        $this->density = $density;
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $this->tuis[] = $tui;
        $view = $this->buildView('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; width: 10ch; height: 25%; background: blue"><p>one two three four</p></div></div>');
        $view->getRoot()->setMediaContext(new MediaContext(\Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $density, false, false, false, null, false, $colors, false));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 10);
        $buffer->write($terminal->getOutput());
        $rows = explode("\n", $buffer->getScreen());
        $this->assertSame('one two', rtrim($rows[0]));
        $this->assertStringContainsString('three', $rows[1]);
        $cells = \Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot::normalize($terminal->getOutput(), 20, 10, [229, 229, 229], [0, 0, 0]);
        foreach ([0, 1, 2] as $column) {
            $this->assertSame($blue, $cells[0][$column][2]);
            $this->assertSame([0, 0, 0], $cells[1][$column][2]);
        }
        $box = $view->querySelector('body > div > div');
        $result = $view->getSession()->render();
        $this->assertSame(16.0, $result->getBounds($box)[0]->height);
        $this->assertSame('blue', $result->getComputedStyle($box)['background-color']);
        if (16 === $colors) {
            $styled = explode("\n", $buffer->getStyledScreen());
            $this->assertStringContainsString('44m', $styled[0], 'Its box in its background.');
            $this->assertStringNotContainsString('44m', $styled[1], 'Its content past it without.');
        }
    }

    #[DataProvider('provideDensities')]
    public function testRelativeElementsKeepTheirFlowSpaceAndPaintAtTheirOffset(Density $density)
    {
        $this->density = $density;
        [, $view, $screen] = $this->mount('<p>one</p><p id="moved" style="position: relative; top: 1; left: 4">moved</p><p>three three</p>');
        $lines = $screen();
        $this->assertSame('one', rtrim($lines[0]));
        $this->assertSame('', rtrim($lines[1]), 'Its room in the flow is kept, empty.');
        $this->assertSame('thremovedee', rtrim($lines[2]), 'Drawn over what is there, transparent past its text.');
        $element = $view->querySelector('#moved');
        $result = $view->getSession()->render();
        $bounds = $result->getBounds($element);
        $this->assertCount(1, $bounds);
        $this->assertSame([32., 32.], [$bounds[0]->y, $bounds[0]->x]);
        $this->assertSame($element, $result->getElementAt(36, 40));
        $this->assertSame('relative', $result->getComputedStyle($element)['position']);
    }

    #[DataProvider('provideFixedHeightsBetweenInsets')]
    public function testAnAbsoluteHeightBetweenInsetsKeepsItsSpecifiedLimit(Density $density, string $height)
    {
        $this->density = $density;
        [, $view, $screen] = $this->mount('<div style="position: relative; height: 7"><div id="box" style="position: absolute; top: 1; bottom: 0; '.$height.'; border: 1px solid">ab</div></div>');
        $this->assertSame(['', '┌──┐', '│ab│', '└──┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
        $element = $view->querySelector('#box');
        $result = $view->getSession()->render();
        $bounds = $result->getBounds($element);
        $this->assertCount(1, $bounds);
        $this->assertSame([16., 0., 32., 48.], [$bounds[0]->y, $bounds[0]->x, $bounds[0]->width, $bounds[0]->height]);
        $this->assertSame($element, $result->getElementAt(12, 40));
    }

    public static function provideFixedHeightsBetweenInsets(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' fixed' => [$density, 'height: 3'];
            yield $density->value.' maximum' => [$density, 'max-height: 3'];
        }
    }

    public static function provideBackgroundProfiles(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' indexed' => [$density, 16, [0, 0, 238]];
            yield $density->value.' truecolor' => [$density, 16777216, [0, 0, 255]];
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->views as [$view, $document, $source]) {
                $this->assertSame($document, $view->getDocument());
                $this->assertSame($source, $document->saveHtml());
            }
        } finally {
            foreach ($this->views as [$view]) {
                $view->unmount();
            }
            foreach ($this->tuis as $tui) {
                $tui->stop();
            }
        }
    }

    private function mount(string $html): array
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $this->tuis[] = $tui;
        $view = $this->buildView($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 10);

        return [$tui, $view, static function () use ($terminal, $buffer): array {
            $buffer->write($terminal->consumeOutput());

            return explode("\n", $buffer->getScreen());
        }];
    }

    private function buildView(string $html): HtmlView
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($this->density));
        $this->views[] = [$view, $view->getDocument(), $view->getDocument()->saveHtml()];

        return $view;
    }
}
