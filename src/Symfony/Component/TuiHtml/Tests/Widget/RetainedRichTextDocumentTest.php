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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Event\LiveRegionChangedEvent;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedRichTextDocumentTest extends TestCase
{
    #[DataProvider('provideOriginalVisibleText')]
    public function testOriginalNodeTextHasTheSameVisibleRows(string $html, int $columns, int $rows, array $expected, Density $density)
    {
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setDensity($density);
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext($columns, $rows));
        $lines = array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $output);
        self::assertSame($expected, $lines);
        if (null !== $bold = $view->querySelector('b')) {
            self::assertSame('700', $view->getSession()->render()->getComputedStyle($bold)['font-weight']);
        }
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideOriginalVisibleText(): iterable
    {
        $cases = [
            'runs' => ["  Hello \n <b> big </b> world  ", 20, 2, ['Hello big world']],
            'space-in-bold' => ['a<b> b</b>', 20, 2, ['a b']],
            'space-before-bold' => ['a <b> b</b>', 20, 2, ['a b']],
            'breaks' => ['a <br> b <br> <b> c</b>', 20, 5, ['a', 'b', 'c']],
            'pre' => ["<div style=\"white-space:pre\">  a\n    b</div>", 20, 5, ['  a', '    b']],
            'ruby-wrap' => ['one two <ruby>漢字<rp>(</rp><rt>kanji</rt><rp>)</rp></ruby>', 9, 5, ['one two', 'kanji', '漢字']],
            'nowrap' => ['<div style="white-space:nowrap;overflow:hidden">a long line of text</div>', 10, 3, ['a long lin']],
            'ellipsis' => ['<div style="white-space:nowrap;overflow:hidden">clipped line of text</div><div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">marked line of text</div>', 10, 3, ['clipped li', 'marked li…']],
        ];
        foreach ($cases as $name => $case) {
            foreach (Density::cases() as $density) {
                yield $name.'-'.$density->value => [...$case, $density];
            }
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testTheOriginalHebrewMarkerStaysIsolatedFromFollowingDigits()
    {
        $view = new HtmlBuilder()->build('<style>li{list-style-position:inside}li::marker{content:"טו. "}</style><li>15 is x</li>');
        $tui = new Tui(null, $terminal = new VirtualTerminal(20, 2));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer(20, 2);
            $screen->write($terminal->getOutput());
            self::assertSame('וט. 15 is x', rtrim(explode("\n", $screen->getScreen())[0]));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testPlainTextIsNotLiveWithoutAnAuthoredLiveOwner()
    {
        $view = new HtmlBuilder()->build('<span>a</span>');
        $texts = [];
        $tui = new Tui(null, $terminal = new VirtualTerminal(40, 5));
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$texts): void { $texts[] = $event->getText(); });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $span = $view->querySelector('span');
            $span->textContent = 'b';
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertSame([], $texts);
            self::assertFalse($span->hasAttribute('aria-live'));
            $screen = new ScreenBuffer(40, 5);
            $screen->write($terminal->getOutput());
            self::assertSame('b', rtrim(explode("\n", $screen->getScreen())[0]));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testChangingAnInlineStyleRepaintsWithoutReplacingItsNativeOwner()
    {
        $view = new HtmlBuilder()->build('<main style="color:red">a <b>bold</b></main>');
        $bold = $view->querySelector('b');
        $context = new RenderContext(20, 2);
        $before = $view->getRoot()->render($context);
        $bold->setAttribute('style', 'font-weight:normal;font-style:italic');
        $after = $view->getRoot()->render($context);
        self::assertNotSame($before, $after);
        self::assertSame(['a bold'], array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $after));
        self::assertSame('italic', $view->getSession()->render()->getComputedStyle($bold)['font-style']);
        self::assertSame($bold, $view->querySelector('b'));
    }

    public function testMarkerControlBytesCannotBecomeTerminalInstructions()
    {
        $marker = "\x1b]0;title\x07• ";
        $view = new HtmlBuilder()->build('<style>li{list-style-position:inside}li::marker{content:attr(data-marker)}</style><li data-marker="'.$marker.'">item</li>');
        $element = $view->querySelector('li');
        $output = $view->getRoot()->render(new RenderContext(20, 3));
        self::assertSame([']0;title• item'], array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $output));
        self::assertSame($marker, $element->getAttribute('data-marker'));
        self::assertStringNotContainsString("\x1b]0;title", implode('', $output));
        self::assertStringNotContainsString("\x07", implode('', $output));
    }

    public function testFormattingUsesComputedCssAndGeneratedContentWithoutChangingSource()
    {
        $view = new HtmlBuilder()->build('<style>main{text-transform:uppercase}main::before{content:"→ "}b::after{content:"!"}span{display:none}</style><main>a <b>bold</b><span><i>hidden</i></span> end</main>');
        $document = $view->getDocument();
        $bold = $document->querySelector('b');
        $source = $document->saveHtml();
        $output = $view->getRoot()->render(new RenderContext(20, 3));
        self::assertSame(['→ A BOLD! END'], array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $output));
        $result = $view->getSession()->render();
        self::assertSame('uppercase', $result->getComputedStyle($bold)['text-transform']);
        self::assertSame('700', $result->getComputedStyle($bold)['font-weight']);
        self::assertSame([], $result->getBounds($document->querySelector('i')));
        self::assertSame($source, $document->saveHtml());
        self::assertSame($bold, $document->querySelector('b'));
    }

    public function testLinksRetainSafeTargetsAndUnsafeSourcesCannotBecomeTerminalInstructions()
    {
        $html = '<a href="https://symfony.com">Symfony</a><br><a href="javascript:alert(1)">nope</a><div>evil'."\x1b[31m".'</div>';
        $view = new HtmlBuilder()->build($html);
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext(20, 4));
        $ansi = implode("\n", $output);
        self::assertSame(['Symfony', 'nope', 'evil'], array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $output));
        self::assertContains("evil\x1b[31m", array_column($view->getSession()->render()->getDisplayList()->getOperations(), 'text'));
        self::assertSame("evil\x1b[31m", $view->getDocument()->querySelector('div')->textContent);
        self::assertStringContainsString(';https://symfony.com'."\x07", $ansi);
        self::assertStringNotContainsString('javascript', $ansi);
        self::assertStringNotContainsString("\x1b[31m", $ansi);
        self::assertSame('javascript:alert(1)', $view->getDocument()->querySelectorAll('a')[1]->getAttribute('href'));
        self::assertSame($source, $view->getDocument()->saveHtml());
        foreach (['https://symfony.com/doc', 'javascript:alert(1)'] as $href) {
            $block = new HtmlBuilder()->build('<a style="display:block" href="'.$href.'">Docs</a>');
            $rows = $block->getRoot()->render(new RenderContext(20, 2));
            self::assertSame(['Docs'], array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $rows));
            self::assertSame($href, $block->querySelector('a')->getAttribute('href'));
            if (str_starts_with($href, 'https:')) {
                self::assertStringContainsString(';'.$href."\x07", implode('', $rows));
            } else {
                self::assertStringNotContainsString('javascript', implode('', $rows));
            }
        }
    }
}
