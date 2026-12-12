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
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedPageRetentionTest extends TestCase
{
    private const PAGE_A = <<<'HTML'
        <!DOCTYPE html>
        <html lang="en"><head><title>Page A</title><style>
            .card:hover .label { display: inline } .label { display: none } a:visited { color: red } .r { fill: red }
            @media (min-width: 60ch) { .wide { display: inline } }
        </style></head>
        <body>
            <h1 id="top">Page A</h1>
            <p>Some <b>text</b> and <a href="#top">a link</a>.</p>
            <a class="card" href="/b" style="display: block">a <span>block</span> link</a>
            <div class="card"><button accesskey="s">Save <span class="label">now</span><span class="wide">!</span></button></div>
            <label for="name">Name</label> <input id="name" tabindex="2" autofocus>
            <dialog id="d"><form method="dialog"><button value="ok">OK</button></form></dialog>
            <div popover id="p">pop</div>
            <p>An icon: <svg width="4" height="2" viewBox="0 0 4 2"><rect class="r" width="4" height="2"/></svg></p>
            <button><svg width="2" height="1" aria-label="Close"><rect width="2" height="1"/></svg></button>
        </body></html>
        HTML;
    private const PAGE_B = '<!DOCTYPE html><html><head><style>p { color: blue }</style></head><body><p>Page <i>B</i></p><button>Back</button></body></html>';

    private array $runtimes = [];

    #[DataProvider('densities')]
    public function testAPageLeftIsNotKept(Density $density)
    {
        [$tui, $terminal] = $this->runtime();
        $builder = new HtmlBuilder();
        $refs = $this->visitPageA($builder, $tui, $density);
        $this->build($builder, self::PAGE_B, $density)->mount($tui);
        $tui->processRender();
        $buffer = new ScreenBuffer(80, 12);
        $buffer->write($terminal->consumeOutput());
        self::assertStringContainsString('Page B', $buffer->getScreen());
        self::assertStringNotContainsString('Page A', $buffer->getScreen());
        $this->assertCollected($refs);
    }

    #[DataProvider('densities')]
    public function testThePageOfTheWholeScreenMountedReplacesTheOneBefore(Density $density)
    {
        [$tui, $terminal] = $this->runtime();
        $builder = new HtmlBuilder();
        $refs = $this->visitPageA($builder, $tui, $density, false);
        $this->build($builder, self::PAGE_B, $density)->mount($tui);
        $tui->processRender();
        $buffer = new ScreenBuffer(80, 12);
        $buffer->write($terminal->consumeOutput());
        self::assertStringContainsString('Page B', $buffer->getScreen());
        self::assertStringNotContainsString('Page A', $buffer->getScreen());
        $this->assertCollected($refs);
    }

    #[DataProvider('densities')]
    public function testAPageLeftIsNotKeptWithAStyleSheetPerPage(Density $density)
    {
        [$tui] = $this->runtime();
        $refs = $this->visitPageA(new HtmlBuilder(), $tui, $density);
        $this->build(new HtmlBuilder(), self::PAGE_B, $density)->mount($tui);
        $tui->processRender();
        $this->assertCollected($refs);
    }

    #[DataProvider('densities')]
    public function testAPageUnmountedIsNotKeptBeforeTheNextOne(Density $density)
    {
        [$tui] = $this->runtime();
        $refs = $this->visitPageA(new HtmlBuilder(), $tui, $density);
        $tui->processRender();
        $this->assertCollected($refs);
    }

    #[DataProvider('densities')]
    public function testAViewCanBeMountedAgain(Density $density)
    {
        [$tui, $terminal] = $this->runtime(40, 6);
        $builder = new HtmlBuilder();
        $a = $this->build($builder, '<style>p { margin: 0 }</style><p>Page A</p>', $density)->mount($tui);
        $tui->processRender();
        $a->unmount();
        $b = $this->build($builder, '<p>Page B</p>', $density)->mount($tui);
        $tui->processRender();
        $b->unmount();
        $a->mount($tui);
        $tui->processRender();
        $buffer = new ScreenBuffer(40, 6);
        $buffer->write($terminal->consumeOutput());
        self::assertStringContainsString('Page A', $buffer->getScreen());
        self::assertStringNotContainsString('Page B', $buffer->getScreen());
    }

    #[DataProvider('densities')]
    public function testAViewLeftAfterTheNextOneIsMountedKeepsTheStylesTheyShare(Density $density)
    {
        [$tui, $terminal] = $this->runtime(40, 6);
        $builder = new HtmlBuilder();
        $a = $this->build($builder, '<style>p { margin: 0 }</style><p>Page A</p>', $density)->mount($tui);
        $tui->processRender();
        $this->build($builder, '<style>.b { text-transform: uppercase }</style><p class="b">Page B</p>', $density)->mount($tui);
        $a->unmount();
        $tui->processRender();
        $buffer = new ScreenBuffer(40, 6);
        $buffer->write($terminal->consumeOutput());
        self::assertStringContainsString('PAGE B', $buffer->getScreen());
        self::assertStringNotContainsString('Page A', $buffer->getScreen());
    }

    #[DataProvider('densities')]
    public function testAViewMountedInAPartOfThePageReplacedGoesWithIt(Density $density)
    {
        [$tui] = $this->runtime();
        $builder = new HtmlBuilder();
        $page = $this->build($builder, '<h1>Page A</h1><div id="panel"></div>', $density)->mount($tui);
        $panel = $page->getById('panel');
        self::assertSame('div', $panel->localName);
        $frame = $page->getDocument()->createElement('iframe');
        $frame->setAttribute('srcdoc', '<p>A part of it</p>');
        $panel->appendChild($frame);
        $tui->processRender();
        $part = $page->getSession()->getEmbeddedSession($frame);
        self::assertNotNull($part);
        self::assertSame('A part of it', $part->getDocument()->querySelector('p')->textContent);
        $refs = [\WeakReference::create($part), \WeakReference::create($part->getDocument()), \WeakReference::create($part->render())];
        unset($page, $panel, $part, $frame);
        $this->build($builder, self::PAGE_B, $density)->mount($tui);
        $tui->processRender();
        while (gc_collect_cycles()) {
        }
        foreach ($refs as $ref) {
            self::assertNull($ref->get());
        }
    }

    #[DataProvider('densities')]
    public function testReplacementDetachesALiveViewAndPreservesNativeApplicationWidgets(Density $density)
    {
        [$tui, $terminal] = $this->runtime();
        $native = new TextWidget('Native status');
        $tui->add($native);
        $builder = new HtmlBuilder();
        $a = $this->build($builder, '<p>Page A</p>', $density)->mount($tui);
        $tui->processRender();
        $b = $this->build($builder, '<p>Page B</p>', $density)->mount($tui);
        $tui->processRender();
        self::assertNull($a->getRoot()->getContext());
        self::assertNotNull($b->getRoot()->getContext());
        self::assertSame($native->getContext(), $b->getRoot()->getContext());
        $buffer = new ScreenBuffer(80, 12);
        $buffer->write($terminal->consumeOutput());
        self::assertStringContainsString('Native status', $buffer->getScreen());
        self::assertStringContainsString('Page B', $buffer->getScreen());
        self::assertStringNotContainsString('Page A', $buffer->getScreen());
        $a->unmount();
        self::assertNotNull($b->getRoot()->getContext());
    }

    #[DataProvider('densities')]
    public function testClearingTheNativeHostReleasesAnUnreferencedPage(Density $density)
    {
        [$tui] = $this->runtime(40, 6);
        $view = $this->build(new HtmlBuilder(), '<p>Page A</p>', $density)->mount($tui);
        $tui->processRender();
        self::assertNotNull($view->getRoot()->getContext());
        $refs = [\WeakReference::create($view->getRoot()), \WeakReference::create($view->getDocument())];
        unset($view);
        $tui->clear();
        $tui->processRender();
        while (gc_collect_cycles()) {
        }
        foreach ($refs as $ref) {
            self::assertNull($ref->get());
        }
    }

    #[DataProvider('densities')]
    public function testTheSameViewCanRemountAfterTheNativeHostIsCleared(Density $density)
    {
        [$tui, $terminal] = $this->runtime(40, 6);
        $view = $this->build(new HtmlBuilder(), '<p>Page A</p>', $density)->mount($tui);
        $tui->processRender();
        $tui->clear();
        self::assertNull($view->getRoot()->getContext());
        $view->mount($tui);
        $tui->processRender();
        self::assertNotNull($view->getRoot()->getContext());
        $buffer = new ScreenBuffer(40, 6);
        $buffer->write($terminal->consumeOutput());
        self::assertStringContainsString('Page A', $buffer->getScreen());
    }

    #[DataProvider('densities')]
    public function testPageTrackingDoesNotRetainTheNativeRuntime(Density $density)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 6));
        $view = $this->build(new HtmlBuilder(), '<title>A</title><p>Page A</p>', $density)->mount($tui);
        $refs = [\WeakReference::create($tui), \WeakReference::create($view->getRoot()), \WeakReference::create($view->getDocument())];
        unset($tui, $view);
        while (gc_collect_cycles()) {
        }
        foreach ($refs as $ref) {
            self::assertNull($ref->get());
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    protected function tearDown(): void
    {
        foreach ($this->runtimes as $tui) {
            $tui->clear();
            $tui->stop();
        }
        $this->runtimes = [];
    }

    private function runtime(int $columns = 80, int $rows = 12): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $this->runtimes[] = $tui;
        $tui->start();

        return [$tui, $terminal];
    }

    private function build(HtmlBuilder $builder, string $html, Density $density): HtmlView
    {
        $view = $builder->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));

        return $view;
    }

    private function visitPageA(HtmlBuilder $builder, Tui $tui, Density $density, bool $unmount = true): array
    {
        $view = $this->build($builder, self::PAGE_A, $density)->mount($tui);
        $refs = ['document' => \WeakReference::create($view->getDocument())];
        foreach ($view->querySelectorAll('a,p,div,button,input,h1,label,dialog,form') as $element) {
            $refs['<'.$element->localName.'> '.\count($refs)] = \WeakReference::create($element);
        }
        $tui->processRender();
        $view->getRoot()->handlePointer(...$this->cellOf($tui, $view, '.card button'));
        $tui->processRender();
        self::assertSame('inline', $view->getSession()->render()->getComputedStyle($view->querySelector('.label'))['display']);
        [$row, $column] = $this->cellOf($tui, $view, 'a.card');
        $view->getRoot()->handlePointer($row, $column, true);
        $tui->processRender();
        self::assertContains('/b', $view->getSession()->getVisitedLinks());
        $view->getSession()->showPopover($view->getById('p'));
        $tui->processRender();
        self::assertNotNull($view->getSession()->render()->getViewportBounds($view->getById('p')));
        $view->getSession()->hidePopover($view->getById('p'));
        self::assertNull($view->getSession()->render()->getViewportBounds($view->getById('p')));
        $tui->handleInput("\t");
        $tui->processRender();
        $refs['view'] = \WeakReference::create($view);
        $refs['root'] = \WeakReference::create($view->getRoot());
        $refs['button'] = \WeakReference::create($view->querySelector('button'));
        $refs['styled'] = \WeakReference::create($view->querySelector('.card'));
        if ($unmount) {
            $view->unmount();
        }

        return $refs;
    }

    private function cellOf(Tui $tui, HtmlView $view, string $selector): array
    {
        $element = $view->querySelector($selector);
        self::assertNotNull($element);
        $view->getSession()->scrollIntoView($element);
        $tui->processRender();
        $rect = $view->getSession()->render()->getViewportBounds($element);
        self::assertNotNull($rect);

        return [(int) floor($rect->y / 16), (int) floor($rect->x / 8)];
    }

    private function assertCollected(array $refs): void
    {
        while (gc_collect_cycles()) {
        }
        $kept = array_keys(array_filter($refs, static fn (\WeakReference $ref) => null !== $ref->get()));
        self::assertSame([], $kept);
        self::assertArrayHasKey('document', $refs);
    }
}
