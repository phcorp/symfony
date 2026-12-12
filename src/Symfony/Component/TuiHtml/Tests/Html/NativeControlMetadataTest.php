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
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Internal\NumericControlPresentation;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeControlMetadataTest extends TestCase
{
    private const HTML = '<style>.plain { appearance: none }</style>
            <input id="code" aria-label="Code" maxlength="4"> <input id="free" aria-label="Free">
            <input id="file" type="file" aria-label="File"> <input id="lang" aria-label="Lang" list="langs"><datalist id="langs"><option>PHP</option></datalist>
            <textarea id="memo" aria-label="Memo" maxlength="9"></textarea> <textarea id="plain-memo" class="plain" aria-label="Plain"></textarea>
            <button id="go">Go</button> <button id="plain-go" class="plain">Go</button>
            <select id="pick" aria-label="Pick"><option>A</option></select> <select id="plain-pick" class="plain" aria-label="Plain pick"><option>A</option></select>
            <input id="age" type="number" aria-label="Age" min="1" max="9" step="0.5"> <input id="count" type="number" aria-label="Count">
            <input id="level" type="range" aria-label="Level" min="10" max="20" step="2"> <input id="plain-level" type="range" class="plain" aria-label="Plain level">
            <select id="one" size="3" aria-label="One"><option>A</option></select> <select id="many" multiple aria-label="Many"><option>A</option></select>
            <select id="plain-many" multiple class="plain" aria-label="Plain many"><option>A</option></select>';

    #[DataProvider('profiles')]
    public function testControlMetadataRemainsOnTheNativeDocument(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $source = $view->getDocument()->saveHtml();
        try {
            foreach (['input' => ['code', 'free', 'file', 'lang', 'age', 'count', 'level', 'plain-level'], 'textarea' => ['memo', 'plain-memo'], 'button' => ['go', 'plain-go'], 'select' => ['pick', 'plain-pick', 'one', 'many', 'plain-many']] as $tag => $ids) {
                foreach ($ids as $id) {
                    self::assertSame($tag, $view->getById($id)->localName);
                    self::assertSame($view->getDocument(), $view->getById($id)->ownerDocument);
                }
            }
            self::assertSame('4', $view->getById('code')->getAttribute('maxlength'));
            self::assertNull($view->getById('free')->getAttribute('maxlength'));
            self::assertSame('9', $view->getById('memo')->getAttribute('maxlength'));
            self::assertNull($view->getById('free')->getAttribute('list'));
            self::assertSame('file', $view->getById('file')->getAttribute('type'));
            self::assertSame('datalist', $view->getById($view->getById('lang')->getAttribute('list'))->localName);
            $result = $view->getSession()->render();
            foreach (['memo', 'go', 'pick', 'level', 'many'] as $id) {
                self::assertNotSame('none', $result->getComputedStyle($view->getById($id))['appearance'] ?? 'auto');
            }
            foreach (['plain-memo', 'plain-go', 'plain-pick', 'plain-level', 'plain-many'] as $id) {
                self::assertSame('none', $result->getComputedStyle($view->getById($id))['appearance']);
            }
            $age = $view->getById('age');
            self::assertSame(['1', '9', '0.5'], [$age->getAttribute('min'), $age->getAttribute('max'), $age->getAttribute('step')]);
            $count = $view->getById('count');
            self::assertSame([null, null, null], [$count->getAttribute('min'), $count->getAttribute('max'), $count->getAttribute('step')]);
            self::assertNull($view->getById('free')->getAttribute('type'));
            $range = NumericControl::range($view->getById('level'));
            self::assertSame([10.0, 20.0, 2.0], [$range['min'], $range['max'], $range['step']]);
            self::assertFalse($view->getById('one')->hasAttribute('multiple'));
            self::assertTrue($view->getById('many')->hasAttribute('multiple'));
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testNativeInputUsesTheDocumentLimitsAndStepSemantics(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $source = $view->getDocument()->saveHtml();
        try {
            foreach (['code' => '1234', 'free' => '12345678901', 'memo' => '123456789'] as $id => $expected) {
                $element = $view->getById($id);
                $session->focus($element);
                $tui->handleInput("\x1b[200~12345678901\x1b[201~");
                self::assertSame($expected, $session->getValue($element));
                self::assertSame($element, $session->getFocusedElement());
            }
            $session->focus($view->getById('free'));
            $tui->handleInput("\x1b[A");
            self::assertSame('12345678901', $session->getValue($view->getById('free')));
            foreach (['age' => ['8.5', '9', '9', '8.5'], 'count' => ['2', '3', '4', '3'], 'level' => ['18', '20', '20', '18']] as $id => [$initial, $up, $again, $down]) {
                $element = $view->getById($id);
                $session->setValue($element, $initial);
                $session->focus($element);
                foreach ([["\x1b[A", $up], ["\x1b[A", $again], ["\x1b[B", $down]] as [$key, $expected]) {
                    $tui->handleInput($key);
                    self::assertSame($expected, $session->getValue($element));
                }
            }
            foreach (['one', 'many'] as $id) {
                $element = $view->getById($id);
                $session->focus($element);
                self::assertSame([], $session->getSelectedValues($element));
                $tui->handleInput(' ');
                self::assertSame('many' === $id ? ['A'] : [], $session->getSelectedValues($element));
                $tui->handleInput(' ');
                self::assertSame([], $session->getSelectedValues($element));
            }
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testDatalistAndTerminalFileCompletionRemainDifferentDevicePolicies(Density $density, int $scale)
    {
        $directory = sys_get_temp_dir().'/html-renderer-metadata-'.bin2hex(random_bytes(8));
        mkdir($directory);
        touch($directory.'/metadata.txt');
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $source = $view->getDocument()->saveHtml();
        try {
            $free = $view->getById('free');
            $session->focus($free);
            $tui->handleInput('P');
            self::assertNull($session->getCompletion($free));
            $lang = $view->getById('lang');
            $session->focus($lang);
            $tui->handleInput('P');
            self::assertSame('HP', $session->getCompletion($lang));
            $tui->handleInput("\t");
            self::assertSame('PHP', $session->getValue($lang));
            $file = $view->getById('file');
            $session->focus($file);
            $tui->handleInput($directory.'/meta');
            self::assertSame('data.txt', $session->getCompletion($file));
            $tui->handleInput("\t");
            self::assertSame($directory.'/metadata.txt', $session->getValue($file));
            self::assertSame($file, $session->getFocusedElement());
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
            unlink($directory.'/metadata.txt');
            rmdir($directory);
        }
    }

    #[DataProvider('provideFractionalRanges')]
    public function testRangeLabelsKeepFractionalValues(string $attributes, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input type="range" '.$attributes.'>');
        $model = NumericControl::range($document->querySelector('input'));
        self::assertSame($expected, trim(NumericControlPresentation::range($model)['label']));
    }

    public static function provideFractionalRanges(): iterable
    {
        yield 'any' => ['step="any" value="0.125"', '0.125'];
        yield 'tiny unrestricted value' => ['step="any" value="1e-16"', '0.0000000000000001'];
        yield 'tiny step' => ['min="0" max="1" step="1e-16" value="3e-16"', '0.0000000000000003'];
        yield 'fractional minimum' => ['min="0.5" step="2" value="2.5"', '2.5'];
        yield 'fractional attribute base' => ['step="2" value="0.5"', '0.5'];
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function mount(Density $density, int $scale): array
    {
        $view = new HtmlBuilder()->build(self::HTML);
        $view->getRoot()->setMediaContext(new MediaContext(120, 60)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $tui = new Tui(null, new VirtualTerminal(120, 60));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $view];
    }
}
