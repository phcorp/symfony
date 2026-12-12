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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedDropdownDecorationTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('decorations')]
    public function testNativeOptionCheckmarksAndPickerIconsRespectAuthoredContent(Density $density, string $css, string $class, string $field, array $rows)
    {
        [$tui, $view, $terminal] = $this->mount($density, '<style>'.$css.'</style><label for="s">Pick</label><select id="s" class="'.$class.'"><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>');
        $select = $view->getById('s');
        $source = $view->getDocument()->saveHtml();
        $view->getSession()->showPicker($select);
        $screen = $this->screen($tui, $terminal);
        self::assertStringContainsString($field, implode('', array_column($screen->getCells()[0], 'char')));
        self::assertSame($rows, $this->optionRows($view, $screen));
        self::assertSame('b', $view->getSession()->getValue($select));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('controlBytes')]
    public function testGeneratedControlBytesCannotExecuteTerminalCommands(Density $density, string $css, string $selected)
    {
        [$tui, $view, $terminal] = $this->mount($density, '<style>'.$css.'</style><label for="s">Pick</label><select id="s"><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>');
        $select = $view->getById('s');
        $view->getSession()->showPicker($select);
        $screen = $this->screen($tui, $terminal);
        self::assertStringContainsString(']0;x+', implode('', array_column($screen->getCells()[0], 'char')));
        self::assertSame($selected, $this->optionRows($view, $screen)[1]);
        $result = $view->getSession()->render();
        $raw = implode('', new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(30, 10)->withDensity($density))->render($result->getDisplayList(), 30, 10));
        self::assertStringNotContainsString("\x1b[2J", $raw);
        self::assertStringNotContainsString("\x1b]0;", $raw);
        self::assertSame('b', $view->getSession()->getValue($select));
    }

    #[DataProvider('densities')]
    public function testNativeRichOptionsPaintTheirDescendantsAndKeepLabelsAndValuesPlain(Density $density)
    {
        $html = '<style>option .ko { color: red }</style><select id="s" aria-label="x"><option>Paris <span class="ok">up</span></option><option selected>Boston <span class="ko">down</span></option></select>';
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        foreach ([['Paris ', 'up', 'ok'], ['Boston ', 'down', 'ko']] as $index => [$text, $status, $class]) {
            $option = $document->querySelectorAll('option')->item($index);
            $span = $document->createElement('span');
            $span->className = $class;
            $span->textContent = $status;
            $option->replaceChildren($document->createTextNode($text), $span);
        }
        [$tui, $view, $terminal] = $this->mount($density, $document);
        $select = $view->getById('s');
        $source = $document->saveHtml();
        $screen = $this->screen($tui, $terminal);
        $first = $screen->getCells()[0];
        $text = implode('', array_column($first, 'char'));
        self::assertStringContainsString('Boston down', $text);
        $down = strpos($text, 'down');
        self::assertNotFalse($down);
        self::assertStringNotContainsString('38;2;255;0;0', $first[$down]['style']);
        $view->getSession()->showPicker($select);
        $screen = $this->screen($tui, $terminal);
        $span = $select->querySelector('option .ko');
        self::assertNotNull($span);
        $bounds = $view->getSession()->render()->getBounds($span);
        self::assertNotEmpty($bounds);
        $row = (int) floor($bounds[0]->y / 16);
        $column = (int) floor($bounds[0]->x / 8);
        self::assertStringContainsString('38;2;255;0;0', $screen->getCells()[$row][$column]['style']);
        self::assertSame(['Paris up', 'Boston down'], array_map(static fn (\Dom\Element $option): string => $option->textContent, iterator_to_array($select->querySelectorAll('option'))));
        self::assertSame('Boston down', $view->getSession()->getValue($select));
        $changes = [];
        $session = $view->getSession();
        $session->on('change', static function (DocumentEvent $event) use (&$changes, $session, $select): void {
            self::assertSame($select, $event->target);
            $changes[] = $session->getValue($select);
        }, $select);
        $session->showPicker($select);
        $tui->handleInput("\x1b[H");
        $tui->handleInput("\r");
        self::assertSame(['Paris up'], $changes);
        self::assertSame('Paris up', $session->getValue($select));
        self::assertSame($source, $document->saveHtml());
        self::assertSame($document, $view->getDocument());
    }

    public static function decorations(): iterable
    {
        $cases = [
            ['select::picker-icon { content: "+" } select::checkmark { content: "*" } .plain::picker-icon, .plain::checkmark { content: none }', '', '[ b + ]', ['  a', '→ b', '  c']],
            ['select::picker-icon{content:"+"}option::checkmark{content:"* "}', '', '[ b + ]', ['  a', '* b', '  c']],
            ['', 'plain', '[ b ▾ ]', ['  a', '→ b', '  c']],
            ['.plain::picker-icon, .plain::checkmark { content: none }', 'plain', '[ b ]', ['  a', '→ b', '  c']],
            ['.plain::picker-icon,.plain option::checkmark{content:none}', 'plain', '[ b ]', ['a', 'b', 'c']],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $index => $case) {
                yield $density->value.' '.$index => [$density, ...$case];
            }
        }
    }

    public static function controlBytes(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' select pseudo' => [$density, 'select::checkmark { content: "\1b[2J*" } select::picker-icon { content: "\1b]0;x\7+" }', '→ b'];
            yield $density->value.' option pseudo' => [$density, 'option::checkmark{content:"\1b[2J* "}select::picker-icon{content:"\1b]0;x\7+"}', '[2J* b'];
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function mount(Density $density, string|\Dom\HTMLDocument $html): array
    {
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(30, 10)->withDensity($density));
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();

        return [$tui, $view, $terminal];
    }

    private function screen(Tui $tui, VirtualTerminal $terminal): ScreenBuffer
    {
        $tui->requestRender();
        $tui->processRender();
        $screen = new ScreenBuffer(30, 10);
        $screen->write($terminal->getOutput());

        return $screen;
    }

    private function optionRows(HtmlView $view, ScreenBuffer $screen): array
    {
        $result = $view->getSession()->render();
        $cells = $screen->getCells();
        $rows = [];
        foreach ($view->getById('s')->querySelectorAll('option') as $option) {
            $bounds = $result->getBounds($option);
            self::assertNotEmpty($bounds);
            $principal = $bounds[0];
            $row = (int) floor($principal->y / 16);
            $column = (int) floor($principal->x / 8);
            $width = (int) ceil($principal->width / 8);
            $rows[] = rtrim(implode('', array_column(\array_slice($cells[$row], $column, $width), 'char')));
        }

        return $rows;
    }
}
