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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

/**
 * The rows the removed widget renderer drew, now drawn by the native document.
 */
class FacadeNativeControlPolicyTest extends TestCase
{
    private const PICKER = '<style>select::picker(select){padding-right:2ch;border-color:cyan}</style><label>Fruit <select id="fruit"><option>Apple</option><option selected>Banana</option><option>Cherry</option></select></label><p>Below</p>';

    public function testComboboxesRemainAtomicInGeneratedInlineRows()
    {
        // Like Chrome, the label on the row of the text of the field, 185px (23 columns) wide with the font of the page
        $this->assertRows(['    ┌─────────────────────┐', 'City│>                    │', '    └─────────────────────┘'], '<label for="city">City</label><input id="city" list="cities" style="border:1px solid;max-width:24ch"><datalist id="cities"><option>Paris</option><option>Lyon</option></datalist>');
    }

    public function testKnownFillControlsUseAllocatedWidthAndRespectAuthoredWidth()
    {
        // Like Chrome, their intrinsic width, not the room (Chrome: a range 129px wide, a progress 10em, in a 320px room)
        $this->assertRows(['━━━━━━━━━━━●─────  7'], '<input type="range" min="0" max="10" value="7" >');
        $this->assertRows(['━━━━━━━━━━━●─────  7'], '<input type="range" min="0" max="10" value="7" style="width:20ch">');
        foreach (['', 'style="width:20ch"'] as $width) {
            // Like Chrome, a bar of color, not of glyphs: three quarters of it filled
            $cells = TerminalCellSnapshot::normalize(NativeDocumentScenario::render('<progress value="75" max="100" '.$width.'></progress>', ['columns' => 40, 'rows' => 15]), 40, 15, [229, 229, 229], [0, 0, 0]);
            $this->assertSame(array_fill(0, 11, [229, 229, 229]), \array_map(static fn (array $cell): array => $cell[2], \array_slice($cells[0], 0, 11)), $width);
            $this->assertSame(array_fill(0, 4, [128, 128, 128]), \array_map(static fn (array $cell): array => $cell[2], \array_slice($cells[0], 11, 4)), $width);
            $this->assertSame('75%', $cells[0][17][0].$cells[0][18][0].$cells[0][19][0]);
            $this->assertArrayNotHasKey(20, $cells[0], 'Authored or not, 20 columns: never the whole room.');
        }
    }

    public function testPopupIsAsWideAsItsSelectAndAsTallAsItsOptions()
    {
        // Like Chrome, the picker is at least as wide as its select, which fills the row of its label: 34 columns
        $this->assertRows(
            [
                'Fruit [ Banana ▾ ]',
                '      ┌────────────────────────────────┐',
                'Below │  Apple                         │',
                '      │→ Banana                        │',
                '      │  Cherry                        │',
                '      └────────────────────────────────┘',
            ],
            self::PICKER,
            ['keys' => 'f6,enter'],
        );
    }

    public function testPopupPaintingInsideNativeTabsRetainsVisibleRowsWithinTheViewport()
    {
        [$tui, $view, $terminal] = self::tabs(self::PICKER);
        try {
            $view->getSession()->focus($view->getById('fruit'));
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\r");
            $tui->processRender();
            $lines = self::lines($terminal);
            $text = implode("\n", $lines);
            $this->assertStringContainsString('Apple', $text);
            $this->assertStringContainsString('Banana', $text);
            $this->assertStringContainsString('Cherry', $text);
            $this->assertStringContainsString('┘', $text);
            $this->assertLessThanOrEqual(15, \count($lines));
        } finally {
            $tui->stop();
        }
    }

    public function testOpeningATabsPopupDoesNotChangeItsFlowHeight()
    {
        [$tui, $view] = self::tabs('<label>Fruit <select id="fruit"><option>Apple</option><option selected>Banana</option><option>Cherry</option></select></label><p>Below</p>');
        try {
            $session = $view->getSession();
            $height = $session->render()->getLayout()->bounds->height;
            $session->showPicker($view->getById('fruit'));
            $tui->processRender();
            $this->assertNotSame([], $session->render()->getBounds($view->getById('fruit'), 'picker'));
            $this->assertSame($height, $session->render()->getLayout()->bounds->height);
        } finally {
            $tui->stop();
        }
    }

    public function testPopupRowsOutsideTheTabsFlowBoxRemainInteractive()
    {
        [$tui, $view] = self::tabs(self::PICKER);
        try {
            $session = $view->getSession();
            $field = $view->getById('fruit');
            $session->focus($field);
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\r");
            $tui->processRender();
            $this->assertNotSame([], $session->render()->getBounds($field, 'picker'));
            // The option Banana, on the fourth row of the screen: under the chrome of the tabs, its third
            $option = $view->getElementAt(5, 10);
            $this->assertSame('option', $option?->localName);
            $this->assertSame($field, $option->parentElement);
            $view->getRoot()->handlePointerAt(5 - 2, 10, true);
            $tui->processRender();
            // Clicked, its option is chosen and the list closes
            $this->assertSame(['Banana'], $session->getSelectedValues($field));
            $this->assertSame([], $session->render()->getBounds($field, 'picker'));
        } finally {
            $tui->stop();
        }
    }

    public function testHostOverflowClipsThePopupPointerWitness()
    {
        foreach (['visible', 'hidden'] as $overflow) {
            [$tui, $view] = self::tabs('<div style="overflow:'.$overflow.'"><style>select::picker(select){padding-right:2ch;border-color:cyan}</style><label>Fruit <select id="fruit"><option>Apple</option><option selected>Banana</option><option>Cherry</option></select></label><p>Below</p></div>');
            try {
                $field = $view->getById('fruit');
                $view->getSession()->showPicker($field);
                $tui->processRender();
                // Like Chrome, the list is in the top layer: no overflow of the page clips it
                $this->assertSame($field, $view->getElementAt(5, 10)?->parentElement, $overflow);
            } finally {
                $tui->stop();
            }
        }
    }

    public function testAuthorPopupWidthOverridesTheNativePreferredWidth()
    {
        // Chrome draws the picker 12 columns wide once the author lifts its minimum, the width of its select
        $lines = self::rows('<style>select::picker(select){padding-right:2ch;width:12ch;min-inline-size:0}</style><label>Fruit <select><option>Apple</option><option selected>Banana</option><option>Cherry</option></select></label><p>Below</p>', ['keys' => 'f6,enter']);
        $this->assertSame('┌', mb_substr($lines[1], 6, 1));
        $this->assertSame('┐', mb_substr($lines[1], 17, 1));
        $this->assertSame('┘', mb_substr($lines[5], 17, 1));
    }

    private function assertRows(array $expected, string $html, array $options = []): void
    {
        $this->assertSame($expected, self::rows($html, $options));
    }

    /**
     * @return list<string> The rows a native document draws, to the last one drawn
     */
    private static function rows(string $html, array $options = []): array
    {
        $screen = new ScreenBuffer(40, 16);
        $screen->write(str_replace('⟨', "\x1b[", NativeDocumentScenario::render($html, $options + ['columns' => 40, 'rows' => 15])));
        $lines = \array_map('rtrim', explode("\n", $screen->getScreen()));
        while ($lines && '' === $lines[array_key_last($lines)]) {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * @return array{Tui, HtmlView, VirtualTerminal} A document, the one tab of a TabsWidget, its chrome on the two first rows
     */
    private static function tabs(string $html): array
    {
        $terminal = new VirtualTerminal(40, 15);
        $tui = new Tui(null, $terminal);
        $tabs = new TabsWidget();
        $tui->add($tabs);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setLabel('One');
        $view->mount($tui, $tabs);
        $tui->start();
        $tui->processRender();

        return [$tui, $view, $terminal];
    }

    private static function lines(VirtualTerminal $terminal): array
    {
        $screen = new ScreenBuffer(40, 15);
        $screen->write($terminal->getOutput());
        $lines = \array_map('rtrim', explode("\n", $screen->getScreen()));
        while ($lines && '' === $lines[array_key_last($lines)]) {
            array_pop($lines);
        }

        return $lines;
    }
}
