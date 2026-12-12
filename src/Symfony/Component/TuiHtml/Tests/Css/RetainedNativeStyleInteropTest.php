<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class RetainedNativeStyleInteropTest extends TestCase
{
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        false === $this->noColor ? putenv('NO_COLOR') : putenv('NO_COLOR='.$this->noColor);
    }

    public function testCondensedFromDensityAttribute()
    {
        $session = (new HtmlRenderer())->createSession('<style>tui-text:condensed { color: red }</style><div data-density="condensed"><tui-text id="inner">x</tui-text><tui-text id="regular" data-density="regular">y</tui-text></div><tui-text id="outside">z</tui-text>', new RenderingContext(640, 384));
        $widget = new DocumentWidget($session);
        $widget->render(new RenderContext(80, 24));
        $document = $session->getDocument();
        $this->assertSame('red', $session->render()->getComputedStyle($document->getElementById('inner'))['color']);
        foreach (['regular', 'outside'] as $id) {
            $this->assertNotSame('red', $session->render()->getComputedStyle($document->getElementById($id))['color']);
        }
        $widget->setDensity(Density::Condensed);
        $widget->render(new RenderContext(80, 24));
        $this->assertSame('red', $session->render()->getComputedStyle($document->getElementById('outside'))['color']);
        $this->assertNotSame('red', $session->render()->getComputedStyle($document->getElementById('regular'))['color']);
    }

    public function testTheCaretTakesTheCaretPropertiesOfItsField()
    {
        $session = (new HtmlRenderer())->createSession('<style>.form { caret-shape: underscore; caret-color: #123456 } input:focus { caret-animation: manual }</style><div class="form"><input id="field"></div><input id="other">', new RenderingContext(640, 384));
        $widget = new DocumentWidget($session);
        $widget->render(new RenderContext(80, 24));
        $result = $session->render();
        $this->assertSame('underscore', $result->getComputedStyle($session->getDocument()->getElementById('field'))['caret-shape']);
        $this->assertSame('#123456', $result->getComputedStyle($session->getDocument()->getElementById('field'))['caret-color']);
        $this->assertSame('auto', $result->getComputedStyle($session->getDocument()->getElementById('other'))['caret-shape'] ?? 'auto');
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(null, $terminal);
        $tui->add($widget);
        $tui->setFocus($widget);
        $tui->start();
        try {
            $tui->processRender();
            $session->focus($session->getDocument()->getElementById('field'));
            $tui->processRender();
            $writer = (new \ReflectionProperty($tui, 'screenWriter'))->getValue($tui);
            $cursor = (new \ReflectionProperty($writer, 'previousCursorPos'))->getValue($writer);
            $this->assertSame(4, $cursor['shape'], 'Inherited underline plus manual animation must reach the physical steady-underline cursor.');
            $this->assertStringContainsString("\x1b]12;#123456", $terminal->getOutput());
            $this->assertSame('underscore', $session->render()->getComputedStyle($session->getDocument()->getElementById('field'))['caret-shape']);
            $session->focus($session->getDocument()->getElementById('other'));
            $tui->processRender();
            $cursor = (new \ReflectionProperty($writer, 'previousCursorPos'))->getValue($writer);
            $this->assertSame(2, $cursor['shape'], 'The original focus rule also makes the unrelated default block cursor steady.');
        } finally {
            $tui->stop();
        }
    }

    public function testNativeInputWidgetKeepsItsDefaultBlockCursor()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $input = new InputWidget();
        $tui->add($input);
        $tui->setFocus($input);
        $tui->start();
        try {
            $tui->processRender();
            $writer = (new \ReflectionProperty($tui, 'screenWriter'))->getValue($tui);
            $cursor = (new \ReflectionProperty($writer, 'previousCursorPos'))->getValue($writer);
            $this->assertSame(1, $cursor['shape']);
            $this->assertStringNotContainsString("\x1b]12;", $terminal->getOutput());
        } finally {
            $tui->stop();
        }
    }

    public function testAutoCaretShapePreservesExplicitColorAndManualAnimation()
    {
        foreach ([['caret-color:#123456', 1], ['caret-shape:auto;caret-animation:manual', 2], ['caret-shape:auto;caret-animation:manual;caret-color:#123456', 2]] as [$style, $shape]) {
            $session = (new HtmlRenderer())->createSession('<input id="field" style="'.$style.'">', new RenderingContext(160, 64));
            $widget = new DocumentWidget($session);
            $terminal = new VirtualTerminal(20, 4);
            $tui = new Tui(null, $terminal);
            $tui->add($widget);
            $tui->setFocus($widget);
            $tui->start();
            try {
                $tui->processRender();
                $writer = (new \ReflectionProperty($tui, 'screenWriter'))->getValue($tui);
                $cursor = (new \ReflectionProperty($writer, 'previousCursorPos'))->getValue($writer);
                $this->assertSame($shape, $cursor['shape']);
                if (str_contains($style, '#123456')) {
                    $this->assertStringContainsString("\x1b]12;#123456\x07", $terminal->consumeOutput());
                    $tui->processRender();
                    $this->assertStringNotContainsString("\x1b]12;", $terminal->consumeOutput());
                }
            } finally {
                $terminal->consumeOutput();
                $tui->stop();
                $this->assertStringContainsString("\x1b]112\x07", $terminal->consumeOutput());
            }
        }
    }

    public function testReplacingTheNativeWriterRestoresItsCursorColor()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $writer = (new \ReflectionProperty($tui, 'screenWriter'))->getValue($tui);
        $writer->writeFrame(new ArrayLineBuffer([AnsiUtils::CURSOR_MARKER_PREFIX."1;#123456\x07X"]));
        $terminal->consumeOutput();
        $tui->setRenderer(new Renderer());
        $this->assertSame("\x1b]112\x07", $terminal->consumeOutput());
    }

    public function testNoColorRestoresTheNativeCursorWithoutLosingItsShape()
    {
        $previous = getenv('NO_COLOR');
        putenv('NO_COLOR');
        $session = (new HtmlRenderer())->createSession('<input style="caret-shape:underscore;caret-animation:manual;caret-color:#123456">', new RenderingContext(160, 64));
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $widget = new DocumentWidget($session);
        $tui->add($widget);
        $tui->setFocus($widget);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertStringContainsString("\x1b]12;#123456\x07", $terminal->consumeOutput());
            putenv('NO_COLOR=1');
            $tui->processRender();
            $output = $terminal->consumeOutput();
            $this->assertStringContainsString("\x1b]112\x07", $output);
            $this->assertStringNotContainsString("\x1b]12;", $output);
            $writer = (new \ReflectionProperty($tui, 'screenWriter'))->getValue($tui);
            $cursor = (new \ReflectionProperty($writer, 'previousCursorPos'))->getValue($writer);
            $this->assertSame(4, $cursor['shape']);
        } finally {
            $tui->stop();
            false === $previous ? putenv('NO_COLOR') : putenv('NO_COLOR='.$previous);
        }
    }
}
