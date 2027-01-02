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
use Symfony\Component\TuiHtml\Style\MediaContext;

class RetainedButtonDropdownDocumentTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testButtonLabelAndNarrowViewportRetainSourceText(Density $density)
    {
        $view = new HtmlBuilder()->build('<button>Save</button>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $this->assertSame(['[ Save ]'], $this->plain($view->getRoot()->render(new RenderContext(40, 1))));
        $view = new HtmlBuilder()->build('<button>Save me</button>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $button = $view->querySelector('button');
        $source = $view->getDocument()->saveHtml();
        $this->assertSame(['[ Save', 'me ]'], $this->plain($view->getRoot()->render(new RenderContext(7, 5))));
        $this->assertSame('Save me', $button->textContent);
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $style = $view->getDocument()->createElement('style');
        $style->textContent = 'button { white-space: nowrap }';
        $view->getDocument()->head->appendChild($style);
        $nowrapSource = $view->getDocument()->saveHtml();
        // The page scrolls to the rest of the label, as in a browser, so its bar is at the bottom of the viewport
        $this->assertSame(['[ Save', '', '', '', '━━━━───'], $this->plain($view->getRoot()->render(new RenderContext(7, 5))));
        $this->assertSame($button, $view->querySelector('button'));
        $this->assertSame('Save me', $button->textContent);
        $this->assertSame($nowrapSource, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testAuthoredPseudoContentControlsTerminalButtonChrome(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>button::before,button::after{content:none}</style><button>OK</button>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $style = $view->querySelector('style');
        $button = $view->querySelector('button');
        $this->assertSame(['OK'], $this->plain($view->getRoot()->render(new RenderContext(20, 5))));
        $style->textContent = 'button::before{content:"< "}button::after{content:none}';
        $this->assertSame(['< OK'], $this->plain($view->getRoot()->render(new RenderContext(20, 5))));
        $style->textContent = 'button::before{content:"< "}';
        $this->assertSame(['< OK ]'], $this->plain($view->getRoot()->render(new RenderContext(20, 5))));
        $this->assertSame($button, $view->querySelector('button'));
    }

    #[DataProvider('provideDensities')]
    public function testButtonPaintSanitizesCompleteAnsiWithoutChangingTheNativeSource(Density $density)
    {
        $view = new HtmlBuilder()->build("<button>Sa\x1b[31mve</button>");
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $button = $view->querySelector('button');
        $this->assertSame("Sa\x1b[31mve", $button->textContent);
        $this->assertSame(['[ Save ]'], $this->plain($view->getRoot()->render(new RenderContext(40, 5))));
        $result = $view->getSession()->render();
        $this->assertSame($result, $view->getSession()->render());
        $button->textContent = 'Other';
        $this->assertSame('Other', $button->textContent);
        $this->assertSame(['[ Other ]'], $this->plain($view->getRoot()->render(new RenderContext(40, 5))));
        $this->assertSame($button, $view->querySelector('button'));
    }

    public function testAuthoredPickerIconAndNoneUseTheNativeSelect()
    {
        $html = '<style>select::picker-icon { content: "+" } select::checkmark { content: "*" } .plain::picker-icon, .plain::checkmark { content: none }</style><label for="s">Pick</label><select id="s" class=""><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>';
        $view = new HtmlBuilder()->build($html);
        $this->assertStringContainsString('[ b + ]', implode('\n', $this->plain($view->getRoot()->render(new RenderContext(30, 10)))));
        $select = $view->querySelector('#s');
        $view->getSession()->showPicker($select);
        $this->assertNotEmpty($view->getSession()->render()->getBounds($select, 'picker'));
        $view->getSession()->hidePicker($select);
        $select->className = 'plain';
        $this->assertStringNotContainsString('+', implode('\n', $this->plain($view->getRoot()->render(new RenderContext(30, 10)))));
        $view->querySelector('style')->textContent = '';
        $this->assertStringContainsString('▾', implode('\n', $this->plain($view->getRoot()->render(new RenderContext(30, 10)))));
        $this->assertSame('b', $view->getSession()->getValue($select));
    }

    public function testGeneratedPickerContentCannotExecuteTerminalControlBytes()
    {
        $html = '<style>select::checkmark { content: "\1b[2J*" } select::picker-icon { content: "\1b]0;x\7+" }</style><label for="s">Pick</label><select id="s" class=""><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>';
        $view = new HtmlBuilder()->build($html);
        $select = $view->querySelector('#s');
        $view->getSession()->showPicker($select);
        $raw = implode('', $view->getRoot()->render(new RenderContext(30, 10)));
        $this->assertStringNotContainsString("\x1b[2J", $raw);
        $this->assertStringNotContainsString("\x1b]0;", $raw);
        $this->assertStringContainsString(']0;x+', AnsiUtils::stripAnsiCodes($raw));
        $this->assertSame('b', $view->getSession()->getValue($select));
    }

    #[DataProvider('provideDensities')]
    public function testAuthoredFlexShrinkOverridesTheTerminalControlWidth(Density $density)
    {
        $view = new HtmlBuilder()->build('<div style="display:flex;width:10ch"><button id="first">Save me</button><button id="last">Close</button></div>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $view->getRoot()->render(new RenderContext(20, 8));
        $first = $view->querySelector('#first');
        $last = $view->querySelector('#last');
        $before = $view->getSession()->render();
        $this->assertSame('0', $before->getComputedStyle($first)['flex-shrink'] ?? '1');
        $style = $view->getDocument()->createElement('style');
        $style->textContent = 'button { flex-shrink: 1 }';
        $view->getDocument()->head->appendChild($style);
        $view->getRoot()->render(new RenderContext(20, 8));
        $after = $view->getSession()->render();
        $this->assertSame('1', $after->getComputedStyle($first)['flex-shrink'] ?? '1');
        $this->assertLessThan($before->getBounds($first)[0]->width, $after->getBounds($first)[0]->width);
        $this->assertLessThanOrEqual(80.0, $after->getBounds($last)[0]->x + $after->getBounds($last)[0]->width);
        $this->assertSame($first, $view->querySelector('#first'));
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    private function plain(array $lines): array
    {
        return \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines);
    }
}
