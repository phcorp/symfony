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
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedIframeSessionTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTheDocumentOfASrcdocIsNestedWithItsOwnStyles(Density $density)
    {
        $view = (new HtmlBuilder())->build('<style>input { caret-shape: bar }</style><input id="outer"><iframe title="Form" srcdoc="<style>input { caret-shape: underscore }</style><input id=inner>"></iframe>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(60, 20));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $host = $view->querySelector('iframe');
            self::assertSame('Form', $host->getAttribute('title'));
            $session = $view->getSession();
            $frame = $session->getEmbeddedSession($host);
            self::assertNotNull($frame);
            $outer = $view->getById('outer');
            $inner = $frame->getDocument()->getElementById('inner');
            self::assertSame('input', $inner->localName);
            self::assertNull($view->querySelector('#inner'));
            self::assertNull($frame->getDocument()->getElementById('outer'));
            self::assertSame('bar', $session->render()->getComputedStyle($outer)['caret-shape']);
            self::assertSame('underscore', $frame->render()->getComputedStyle($inner)['caret-shape']);
            self::assertSame([], $session->render()->getComputedStyle($inner));
            self::assertSame([], $frame->render()->getComputedStyle($outer));
            $session->focus($outer);
            $tui->handleInput("\t");
            self::assertSame($frame, $session->getFocusedSession());
            self::assertSame($inner, $frame->getFocusedElement());
            $tui->handleInput('inner value');
            self::assertSame('inner value', $frame->getValue($inner));
            self::assertSame('', $session->getValue($outer));
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testTheKeysOfAFrameWork(Density $density)
    {
        $view = (new HtmlBuilder())->build('<input id="outer"><iframe srcdoc="<input id=inner accesskey=k>"></iframe>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(60, 20));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $frame = $view->getSession()->getEmbeddedSession($view->querySelector('iframe'));
            self::assertNotNull($frame);
            $tui->handleInput("\x1bk");
            self::assertSame($frame, $view->getSession()->getFocusedSession());
            self::assertSame($frame->getDocument()->getElementById('inner'), $frame->getFocusedElement());
            $tui->handleInput('key value');
            self::assertSame('key value', $frame->getValue($frame->getFocusedElement()));
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testFramesNestThreeDeepAtMost(Density $density)
    {
        $html = '<p>4</p>';
        foreach ([3, 2, 1] as $level) {
            $html = '<p>'.$level.'</p><iframe srcdoc="'.htmlspecialchars($html).'"></iframe>';
        }
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $session = $view->getSession();
        $depth = 0;
        while (null !== $host = $session->getDocument()->querySelector('iframe')) {
            $child = $session->getEmbeddedSession($host);
            if (null === $child) {
                break;
            }
            ++$depth;
            self::assertSame((string) ($depth + 1), $child->getDocument()->querySelector('p')->textContent);
            $session = $child;
        }
        self::assertSame(3, $depth);
    }

    #[DataProvider('densities')]
    public function testWithoutALoaderASrcIsNotLoaded(Density $density)
    {
        $view = (new HtmlBuilder())->build('<iframe src="https://example.com" title="Example"></iframe>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        self::assertNull($view->getSession()->getEmbeddedSession($view->querySelector('iframe')));
        self::assertSame('https://example.com', $view->querySelector('iframe')->getAttribute('src'));
    }

    #[DataProvider('densities')]
    public function testTheDocumentOfASrc(Density $density)
    {
        $documents = ['help.html' => '<p id="help">Help</p>', 'logo.png' => "\x89PNG\xff\xfe"];
        $loader = new ResourceLoader(static fn (string $src) => $documents[$src] ?? throw new \RuntimeException('Not found.'));
        $view = (new HtmlBuilder(new RenderingContext(640, 480, null, $loader)))->build('<iframe src="help.html" title="Help"></iframe><iframe src="data:text/html,%3Cp%20id%3Dinline%3EInline%3C%2Fp%3E"></iframe><iframe src="missing.html" title="Missing"></iframe><iframe src="logo.png" title="Logo"></iframe><iframe srcdoc="<p id=doc>Doc</p>" src="help.html"></iframe>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $terminal = new VirtualTerminal(80, 30);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $hosts = $view->querySelectorAll('iframe');
            $session = $view->getSession();
            $frames = array_map($session->getEmbeddedSession(...), $hosts);
            self::assertCount(3, array_filter($frames));
            self::assertNotNull($frames[0]->getDocument()->getElementById('help'));
            self::assertNotNull($frames[1]->getDocument()->getElementById('inline'));
            self::assertNull($frames[2]);
            self::assertNull($frames[3]);
            self::assertNotNull($frames[4]->getDocument()->getElementById('doc'));
            self::assertNull($frames[4]->getDocument()->getElementById('help'));
            $screen = new ScreenBuffer(80, 30);
            $screen->write($terminal->consumeOutput());
            self::assertStringContainsString('[Missing]', $screen->getScreen());
            self::assertStringContainsString('[Logo]', $screen->getScreen());
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testAnAttachedFrameCanBeMountedAloneAndRemounted(Density $density)
    {
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal);
        $page = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<p>outer</p><iframe srcdoc="&lt;style&gt;p { color: #123456 }&lt;/style&gt;&lt;p id=inner&gt;inner&lt;/p&gt;"></iframe>');
        $page->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $page->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $session = $page->getSession()->getEmbeddedSession($page->querySelector('iframe'));
            self::assertNotNull($session);
            $frame = new HtmlView($session);
            $frame->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
            $frame->mount($tui);
            $tui->processRender();
            $page->unmount();
            $tui->requestRender();
            $tui->processRender();
            $inner = $frame->getById('inner');
            self::assertSame('#123456', $session->render()->getComputedStyle($inner)['color']);
            $frame->unmount();
            $frame->mount($tui);
            $tui->processRender();
            self::assertSame('#123456', $session->render()->getComputedStyle($inner)['color']);
            self::assertSame($inner, $frame->getById('inner'));
            $screen = new ScreenBuffer(30, 8);
            $screen->write($terminal->consumeOutput());
            self::assertStringContainsString('inner', $screen->getScreen());
            self::assertStringNotContainsString('outer', $screen->getScreen());
        } finally {
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
