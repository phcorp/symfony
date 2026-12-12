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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;

class RetainedButtonDropdownDocumentTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testButtonLabelAndNarrowViewportRetainSourceText(Density $density)
    {
        $view = new HtmlBuilder()->build('<button>Save</button>');
        $view->getRoot()->setDensity($density);
        self::assertSame(['[ Save ]'], $this->plain($view->getRoot()->render(new RenderContext(40, 1))));
        $view = new HtmlBuilder()->build('<button>Save me</button>');
        $view->getRoot()->setDensity($density);
        $button = $view->querySelector('button');
        $source = $view->getDocument()->saveHtml();
        self::assertSame(['[ Save', 'me ]'], $this->plain($view->getRoot()->render(new RenderContext(7, 5))));
        self::assertSame('Save me', $button->textContent);
        self::assertSame($source, $view->getDocument()->saveHtml());
        $style = $view->getDocument()->createElement('style');
        $style->textContent = 'button { white-space: nowrap }';
        $view->getDocument()->head->appendChild($style);
        $nowrapSource = $view->getDocument()->saveHtml();
        // The page scrolls to the rest of the label, as in a browser, so its bar is at the bottom of the viewport
        self::assertSame(['[ Save', '', '', '', '━━━━───'], $this->plain($view->getRoot()->render(new RenderContext(7, 5))));
        self::assertSame($button, $view->querySelector('button'));
        self::assertSame('Save me', $button->textContent);
        self::assertSame($nowrapSource, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testAuthoredPseudoContentControlsTerminalButtonChrome(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>button::before,button::after{content:none}</style><button>OK</button>');
        $view->getRoot()->setDensity($density);
        $style = $view->querySelector('style');
        $button = $view->querySelector('button');
        self::assertSame(['OK'], $this->plain($view->getRoot()->render(new RenderContext(20, 5))));
        $style->textContent = 'button::before{content:"< "}button::after{content:none}';
        self::assertSame(['< OK'], $this->plain($view->getRoot()->render(new RenderContext(20, 5))));
        $style->textContent = 'button::before{content:"< "}';
        self::assertSame(['< OK ]'], $this->plain($view->getRoot()->render(new RenderContext(20, 5))));
        self::assertSame($button, $view->querySelector('button'));
    }

    #[DataProvider('provideDensities')]
    public function testButtonPaintSanitizesCompleteAnsiWithoutChangingTheNativeSource(Density $density)
    {
        $view = new HtmlBuilder()->build("<button>Sa\x1b[31mve</button>");
        $view->getRoot()->setDensity($density);
        $button = $view->querySelector('button');
        self::assertSame("Sa\x1b[31mve", $button->textContent);
        self::assertSame(['[ Save ]'], $this->plain($view->getRoot()->render(new RenderContext(40, 5))));
        $result = $view->getSession()->render();
        self::assertSame($result, $view->getSession()->render());
        $button->textContent = 'Other';
        self::assertSame('Other', $button->textContent);
        self::assertSame(['[ Other ]'], $this->plain($view->getRoot()->render(new RenderContext(40, 5))));
        self::assertSame($button, $view->querySelector('button'));
    }

    public function testAuthoredPickerIconAndNoneUseTheNativeSelect()
    {
        $html = '<style>select::picker-icon { content: "+" } select::checkmark { content: "*" } .plain::picker-icon, .plain::checkmark { content: none }</style><label for="s">Pick</label><select id="s" class=""><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>';
        $view = new HtmlBuilder()->build($html);
        self::assertStringContainsString('[ b + ]', implode('\n', $this->plain($view->getRoot()->render(new RenderContext(30, 10)))));
        $select = $view->querySelector('#s');
        $view->getSession()->showPicker($select);
        self::assertNotEmpty($view->getSession()->render()->getBounds($select, 'picker'));
        $view->getSession()->hidePicker($select);
        $select->className = 'plain';
        self::assertStringNotContainsString('+', implode('\n', $this->plain($view->getRoot()->render(new RenderContext(30, 10)))));
        $view->querySelector('style')->textContent = '';
        self::assertStringContainsString('▾', implode('\n', $this->plain($view->getRoot()->render(new RenderContext(30, 10)))));
        self::assertSame('b', $view->getSession()->getValue($select));
    }

    public function testGeneratedPickerContentCannotExecuteTerminalControlBytes()
    {
        $html = '<style>select::checkmark { content: "\1b[2J*" } select::picker-icon { content: "\1b]0;x\7+" }</style><label for="s">Pick</label><select id="s" class=""><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>';
        $view = new HtmlBuilder()->build($html);
        $select = $view->querySelector('#s');
        $view->getSession()->showPicker($select);
        $raw = implode('', $view->getRoot()->render(new RenderContext(30, 10)));
        self::assertStringNotContainsString("\x1b[2J", $raw);
        self::assertStringNotContainsString("\x1b]0;", $raw);
        self::assertStringContainsString(']0;x+', AnsiUtils::stripAnsiCodes($raw));
        self::assertSame('b', $view->getSession()->getValue($select));
    }

    #[DataProvider('provideDensities')]
    public function testAuthoredFlexShrinkOverridesTheTerminalControlWidth(Density $density)
    {
        $view = new HtmlBuilder()->build('<div style="display:flex;width:10ch"><button id="first">Save me</button><button id="last">Close</button></div>');
        $view->getRoot()->setDensity($density);
        $view->getRoot()->render(new RenderContext(20, 8));
        $first = $view->querySelector('#first');
        $last = $view->querySelector('#last');
        $before = $view->getSession()->render();
        self::assertSame('0', $before->getComputedStyle($first)['flex-shrink'] ?? '1');
        $style = $view->getDocument()->createElement('style');
        $style->textContent = 'button { flex-shrink: 1 }';
        $view->getDocument()->head->appendChild($style);
        $view->getRoot()->render(new RenderContext(20, 8));
        $after = $view->getSession()->render();
        self::assertSame('1', $after->getComputedStyle($first)['flex-shrink'] ?? '1');
        self::assertLessThan($before->getBounds($first)[0]->width, $after->getBounds($first)[0]->width);
        self::assertLessThanOrEqual(80.0, $after->getBounds($last)[0]->x + $after->getBounds($last)[0]->width);
        self::assertSame($first, $view->querySelector('#first'));
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    private function plain(array $lines): array
    {
        return array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines);
    }
}
