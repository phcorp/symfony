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

class CheckboxRadioDocumentTest extends TestCase
{
    public function testAuthorPseudoContentReplacesTheTerminalCheckboxChrome()
    {
        $view = new HtmlBuilder()->build('<style>input{appearance:none;width:auto}input::before{content:none}</style><input type="checkbox" checked>');
        $this->assertSame([''], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(20, 1))));
        $view->getDocument()->querySelector('style')->textContent = 'input{appearance:none;width:auto}input::before{content:"✓"}input::after{content:" done"}';
        $this->assertSame(['✓ done'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(20, 1))));
    }

    public function testRendersTheBox()
    {
        $unchecked = new HtmlBuilder()->build('<input type="checkbox">');
        $checked = new HtmlBuilder()->build('<input type="checkbox" checked>');
        $this->assertSame(['[ ]'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $unchecked->getRoot()->render(new RenderContext(10, 1))));
        $this->assertSame(['[x]'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $checked->getRoot()->render(new RenderContext(10, 1))));
    }

    #[DataProvider('provideNarrowCheckboxes')]
    public function testNarrowerThanItsBoxItDrawsAMark(bool $checked, int $columns, string $expected)
    {
        $view = new HtmlBuilder()->build('<input type="checkbox"'.($checked ? ' checked' : '').'>');
        $this->assertSame([$expected], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext($columns, 1))));
    }

    public static function provideNarrowCheckboxes(): iterable
    {
        yield 'checked two columns' => [true, 2, '☑'];
        yield 'unchecked one column' => [false, 1, '☐'];
    }

    public function testViewportResizeChoosesCompactChromeInBothDensities()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $view = new HtmlBuilder()->build('<input type="checkbox" checked>');
            $source = $view->getDocument()->saveHtml();
            $widget = $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            foreach ([[3, '[x]'], [2, '☑'], [1, '☑'], [3, '[x]']] as [$columns, $expected]) {
                $this->assertSame([$expected], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $widget->render(new RenderContext($columns, 1))));
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    public function testAuthorContentAndWidthWinOverCompactViewportChrome()
    {
        $view = new HtmlBuilder()->build('<style>input{width:2ch}input::before{content:"Y"}</style><input type="checkbox" checked>');
        $this->assertSame(['Y'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(2, 1))));
        $input = $view->querySelector('input');
        $this->assertSame(16.0, $view->getSession()->render()->getBounds($input)[0]->width);
    }

    public function testNarrowAuthoredElementInWideViewportKeepsCssClipping()
    {
        $view = new HtmlBuilder()->build('<input type="checkbox" checked style="width:2ch">');
        $this->assertSame(['[x'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(10, 1))));
    }

    public function testNativeInputDispatchUsesCoreCheckedStateAndEvents()
    {
        $view = new HtmlBuilder()->build('<input id="c" type="checkbox" value="yes"><input id="s" type="radio" name="size" value="s"><input id="l" type="radio" name="size" value="l" checked>');
        $session = $view->getSession();
        $widget = $view->getRoot();
        $widget->render(new RenderContext(20, 2));
        $checkbox = $view->getById('c');
        $small = $view->getById('s');
        $large = $view->getById('l');
        $events = [];
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function ($event) use (&$events, $session): void {
                $events[] = [$event->type, $event->target->id, $session->isChecked($event->target)];
            });
        }
        $session->focus($checkbox);
        $widget->handleInput(' ');
        $widget->handleInput(' ');
        $widget->handleInput("\r");
        $session->focus($small);
        $widget->handleInput(' ');
        $widget->handleInput(' ');
        $this->assertSame([['input', 'c', true], ['change', 'c', true], ['input', 'c', false], ['change', 'c', false], ['input', 's', true], ['change', 's', true]], $events);
        $this->assertFalse($session->isChecked($checkbox));
        $this->assertTrue($session->isChecked($small));
        $this->assertFalse($session->isChecked($large));
        $this->assertSame($small, $session->getFocusedElement());
        $this->assertSame('yes', $session->getValue($checkbox));
        $this->assertFalse($checkbox->hasAttribute('checked'));
        $this->assertFalse($small->hasAttribute('checked'));
        $this->assertTrue($large->hasAttribute('checked'));
    }

    public function testRendersTheCircleWithoutAnImperativeGroupObject()
    {
        $unchecked = new HtmlBuilder()->build('<input type="radio">');
        $checked = new HtmlBuilder()->build('<input type="radio" checked>');
        $this->assertSame(['( )'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $unchecked->getRoot()->render(new RenderContext(10, 1))));
        $this->assertSame(['(•)'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $checked->getRoot()->render(new RenderContext(10, 1))));
        $this->assertFalse($unchecked->querySelector('input')->hasAttribute('name'));
    }
}
