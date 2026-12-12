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
use Symfony\Component\Tui\Ansi\AnsiCodeTracker;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeDocumentInteropTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testNativeSiblingsKeepTheirNaturalRowsAcrossSourceMutation(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<p id="p" style="margin:0">Hello</p>');
        $view->getRoot()->setMediaContext(new MediaContext(30, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $paragraph = $view->getById('p');
        $outer = new ContainerWidget();
        $before = new TextWidget('BEFORE');
        $after = new TextWidget('AFTER');
        $outer->add($before);
        $outer->add($view->getRoot());
        $outer->add($after);
        $renderer = new Renderer();
        $lines = $this->unpaintedPaddingRows($renderer->renderFrame($outer, 30, 8)->toArray());
        self::assertSame(['BEFORE', 'Hello', 'AFTER'], $lines);
        self::assertNotNull($view->getSession()->render());
        $rootBounds = $renderer->getWidgetRect($view->getRoot());
        self::assertSame(1, $rootBounds->row + (int) ($view->getSession()->render()->getBounds($paragraph)[0]->y / (16 * $scale)));
        self::assertSame(2, $renderer->getWidgetRect($after)->row);
        $paragraph->textContent = 'Changed';
        $view->getSession()->invalidate();
        $view->getRoot()->invalidate();
        $lines = $this->unpaintedPaddingRows($renderer->renderFrame($outer, 30, 8)->toArray());
        self::assertSame(['BEFORE', 'Changed', 'AFTER'], $lines);
        self::assertSame($paragraph, $view->getById('p'));
    }

    #[DataProvider('profiles')]
    public function testMountedSourceInputKeepsFocusAndMutationCallbacks(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<style>p{margin:0}input{width:10ch}</style><input id="field"><p id="message">initial</p>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $field = $view->getById('field');
        $message = $view->getById('message');
        $session = $view->getSession();
        $changes = [];
        $unsubscribe = $session->on('input', static function (DocumentEvent $event) use (&$changes, $message, $session): void {
            $value = $session->getValue($event->target);
            $changes[] = [$event->target, $value];
            $message->textContent = 'changed '.$value;
        }, $field);
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $renderer = new Renderer();
        $tui->setRenderer($renderer);
        $host = new ContainerWidget();
        $tui->add(new TextWidget('HEADER'));
        $tui->add($host);
        $view->mount($tui, $host);
        $tui->add(new TextWidget('FOOTER'));
        try {
            $tui->start();
            $tui->processRender();
            self::assertSame($view->getDocument()->body, $field->parentNode);
            self::assertNotNull($view->getRoot()->getContext());
            $session->focus($field);
            $tui->setFocus($view->getRoot());
            $tui->handleInput('x');
            $tui->processRender();
            self::assertSame($field, $session->getFocusedElement());
            self::assertSame('x', $session->getValue($field));
            self::assertSame([[$field, 'x']], $changes);
            self::assertSame('changed x', $message->textContent);
            $screen = new ScreenBuffer(40, 10);
            $screen->write($terminal->getOutput());
            self::assertStringContainsString('changed x', $screen->getScreen());
            self::assertNotEmpty($session->render()->getBounds($field));
            self::assertSame(1, $tui->getWidgetRect($view->getRoot())->row + (int) ($session->render()->getBounds($field)[0]->y / (16 * $scale)));
            self::assertStringContainsString('FOOTER', AnsiUtils::stripAnsiCodes($terminal->getOutput()));
            $view->unmount();
            self::assertNull($view->getRoot()->getContext());
        } finally {
            $unsubscribe();
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testUnmountReleasesDocumentRootAndCanRemountTheSameView(Density $density, int $scale)
    {
        $builder = new HtmlBuilder();
        $view = $builder->build('<p style="margin:0">Hello</p>');
        $view->getRoot()->setMediaContext(new MediaContext(30, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $root = $view->getRoot();
        $reference = \WeakReference::create($root);
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $tui->setRenderer(new Renderer());
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $view->unmount();
            self::assertNull($root->getContext());
            $view->mount($tui);
            $tui->processRender();
            self::assertNotNull($view->getSession()->render());
            $view->unmount();
        } finally {
            $view->unmount();
            $tui->stop();
        }
        unset($view, $root);
        gc_collect_cycles();
        self::assertNull($reference->get(), 'An externally retained builder must not retain an unmounted root.');
        $next = $builder->build('<p>Again</p>');
        $again = $next->getSession()->render();
        self::assertSame('Again', $again->getDocument()->querySelector('p')->textContent);
        self::assertNotEmpty($again->getDisplayList()->getOperations());
    }

    #[DataProvider('profiles')]
    public function testKeyboardPickerKeepsSourceSelectionWithoutDuplicateChrome(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<style>select::picker-icon{content:"@"}</style><select id="choice"><option>A</option><option>B</option></select>');
        $view->getRoot()->setMediaContext(new MediaContext(30, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $select = $view->getById('choice');
        $options = iterator_to_array($select->querySelectorAll('option'));
        $root = $view->getRoot();
        $session = $view->getSession();
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $tui->setRenderer($renderer);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $cache = $view->getRoot()->getCurrentRenderCache();
            self::assertNotNull($cache);
            $initial = AnsiUtils::stripAnsiCodes(implode("\n", $cache->toArray()));
            self::assertSame(1, substr_count($initial, '@'));
            $session->focus($select);
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\x1b[B");
            self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
            self::assertSame($select, $session->getFocusedElement());
            $tui->handleInput("\x1b[B");
            $tui->handleInput("\r");
            $tui->processRender();
            self::assertSame([], $session->render()->getBounds($select, 'picker'));
            self::assertSame($select, $session->getFocusedElement());
            self::assertSame('B', $session->getValue($select));
            self::assertSame($select, $view->getById('choice'));
            self::assertSame($options, iterator_to_array($select->querySelectorAll('option')));
            self::assertSame($root, $view->getRoot());
            self::assertSame($root, $tui->getFocus());
            self::assertFalse($options[1]->hasAttribute('selected'));
            self::assertSame($options[1], $select->querySelectorAll('option')->item(1));
            $cache = $view->getRoot()->getCurrentRenderCache();
            self::assertNotNull($cache);
            $chosen = AnsiUtils::stripAnsiCodes(implode("\n", $cache->toArray()));
            self::assertStringContainsString('B', $chosen);
            self::assertSame(1, substr_count($chosen, '@'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function unpaintedPaddingRows(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $plain = AnsiUtils::stripAnsiCodes($line);
            $trimmed = rtrim($plain, ' ');
            if ($plain !== $trimmed) {
                $screen = new ScreenBuffer(\strlen($plain), 1);
                $screen->write($line);
                $cells = $screen->getCells()[0];
                $painted = false;
                for ($column = \strlen($trimmed); $column < \strlen($plain); ++$column) {
                    $tracker = new AnsiCodeTracker();
                    $tracker->processText($cells[$column]['style']);
                    $painted = $painted || ' ' !== $cells[$column]['char'] || $tracker->paintsCells();
                }
                self::assertFalse($painted);
            }
            $rows[] = $trimmed;
        }

        return $rows;
    }
}
