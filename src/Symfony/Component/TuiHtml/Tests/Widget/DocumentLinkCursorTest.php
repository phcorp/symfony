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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class DocumentLinkCursorTest extends TestCase
{
    public function testFocusedLinkHasATerminalCursorWithoutACoreEditingCaret()
    {
        $session = (new HtmlRenderer())->createSession('<a href="/same">First</a> <a id="second" href="/same">Second</a>', new RenderingContext(160, 64));
        $widget = new DocumentWidget($session);
        $widget->setFocused(true);
        $session->focus($session->getDocument()->querySelector('#second'));
        $lines = $widget->render(new RenderContext(20, 4));
        $this->assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, implode('', $lines));
        $this->assertSame([], array_values(array_filter(iterator_to_array($session->render()->getDisplayList()), static fn (array $op): bool => 'caret' === $op['type'])));
    }

    public function testFocusMovesBetweenEqualHrefLinksAndNeverContaminatesCachedLines()
    {
        $session = (new HtmlRenderer())->createSession('<a id="first" href="/same">First</a> <a id="second" href="/same">Second</a>', new RenderingContext(160, 64));
        $widget = new DocumentWidget($session);
        $context = new RenderContext(20, 4);
        $plain = $widget->render($context);
        $this->assertNull($this->cursor($plain));
        $session->focus($session->getDocument()->querySelector('#first'));
        $this->assertNull($this->cursor($widget->render($context)));
        $widget->setFocused(true);
        $session->focus($session->getDocument()->querySelector('#first'));
        $this->assertSame([0, 0], $this->cursor($widget->render($context)));
        $session->focus($session->getDocument()->querySelector('#second'));
        $this->assertSame([6, 0], $this->cursor($widget->render($context)));
        $this->assertSame([6, 0], $this->cursor($widget->render($context)));
        $widget->setFocused(false);
        $this->assertSame($plain, $widget->render($context));
    }

    #[DataProvider('provideVisibility')]
    public function testTheCueUsesPaintedClippedTerminalCells(string $html, ?array $expected)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(160, 64));
        $widget = new DocumentWidget($session);
        $widget->setFocused(true);
        $target = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('target' === $element->id) {
                $target = $element;
            }
        }
        $this->assertNotNull($target);
        $session->focus($target);
        $lines = $widget->render(new RenderContext(20, 4));
        $this->assertSame($expected, $this->cursor($lines));
        $this->assertSame([], array_values(array_filter(iterator_to_array($session->render()->getDisplayList()), static fn (array $op): bool => 'caret' === $op['type'])));
    }

    public static function provideVisibility(): iterable
    {
        yield 'pointer events do not control keyboard focus' => ['<a id="target" href="/x" style="pointer-events:none">Link</a>', [0, 0]];
        yield 'translation' => ['<a id="target" href="/x" style="display:inline-block;transform:translate(16px,16px)">Link</a>', [2, 1]];
        yield 'fully clipped' => ['<div style="width:16px;overflow:clip"><a id="target" href="/x" style="display:inline-block;transform:translateX(32px)">Link</a></div>', null];
        yield 'rounded ancestor' => ['<div style="width:64px;height:64px;border-radius:32px;overflow:clip"><a id="target" href="/x">Link</a></div>', [1, 0]];
        yield 'ancestor opacity' => ['<div style="opacity:0"><a id="target" href="/x">Link</a></div>', null];
        yield 'transparent foreground' => ['<a id="target" href="/x" style="color:transparent">Link</a>', null];
        yield 'transparent over painted text' => ['X<a id="target" href="/x" style="position:absolute;left:0;top:0;color:transparent">Link</a>', null];
        yield 'opacity over painted text' => ['X<div style="opacity:0;position:absolute;left:0;top:0"><a id="target" href="/x">Link</a></div>', null];
        yield 'filter opacity over painted text' => ['X<div style="filter:opacity(0);position:absolute;left:0;top:0"><a id="target" href="/x">Link</a></div>', null];
        yield 'hidden foreground' => ['<a id="target" href="/x" style="visibility:hidden">Link</a>', null];
        yield 'unsupported terminal rotation has no guessed cue' => ['<a id="target" href="/x" style="display:inline-block;transform:rotate(20deg)">Link</a>', null];
        yield 'shadow source' => ['<div><template shadowrootmode="open"><a id="target" href="/x">Link</a></template></div>', [0, 0]];
        yield 'slotted source' => ['<div>Link<template shadowrootmode="open"><a id="target" href="/x"><slot></slot></a></template></div>', [0, 0]];
        yield 'nested inline' => ['<a id="target" href="/x"><span><b>Link</b></span></a>', [0, 0]];
    }

    public function testAnEditingCaretKeepsItsExistingPositionAndShape()
    {
        $session = (new HtmlRenderer())->createSession('<input id="input" value="ABC"><a href="/same">Link</a>', new RenderingContext(240, 64));
        $widget = new DocumentWidget($session);
        $widget->setFocused(true);
        $session->focus($session->getDocument()->querySelector('#input'));
        $lines = $widget->render(new RenderContext(30, 4));
        $this->assertNotNull($this->cursor($lines));
        $this->assertSame(1, substr_count(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX));
        $this->assertNotEmpty(array_values(array_filter(iterator_to_array($session->render()->getDisplayList()), static fn (array $op): bool => 'caret' === $op['type'])));
    }

    public function testAScrolledLinkHasTheCursorWithoutBuildingTheContentOutOfView()
    {
        $paragraphs = '';
        for ($i = 0; $i < 100; ++$i) {
            $paragraphs .= '<p id="p'.$i.'" style="margin:0">x <a href="/'.$i.'">link</a></p>';
        }
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:32px;overflow:auto;line-height:16px">'.$paragraphs.'</div>', new RenderingContext(160, 64));
        $scroller = $session->getDocument()->getElementById('s');
        $widget = new DocumentWidget($session);
        $context = new RenderContext(20, 4);
        $widget->setFocused(true);
        // Focusing measures every link and reveals this one, at the bottom of the scroller
        $session->focus($session->getDocument()->querySelector('#p50 a'));
        $widget->render($context);
        $session->scroll($scroller, 0, 800);

        $this->assertSame([2, 0], $this->cursor($widget->render($context)));
        $last = self::fragmentOf($session->render()->getLayout(), $scroller)->children[99];
        $this->assertNotEmpty($last->children);
        $class = new \ReflectionClass(Fragment::class);
        $this->assertTrue(array_all($last->children, static fn (Fragment $child): bool => $class->isUninitializedLazyObject($child)));
    }

    private function cursor(array $lines): ?array
    {
        foreach ($lines as $row => $line) {
            if (false !== $at = strpos($line, AnsiUtils::CURSOR_MARKER_PREFIX)) {
                return [AnsiUtils::visibleWidth(substr($line, 0, $at)), $row];
            }
        }

        return null;
    }

    private static function fragmentOf(Fragment $fragment, \Dom\Element $element): ?Fragment
    {
        if ($fragment->node === $element) {
            return $fragment;
        }
        foreach ($fragment->children as $child) {
            if (null !== $found = self::fragmentOf($child, $element)) {
                return $found;
            }
        }

        return null;
    }
}
