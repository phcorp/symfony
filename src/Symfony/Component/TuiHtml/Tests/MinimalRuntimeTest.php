<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\CellBuffer;

final class MinimalRuntimeTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDefaultViewsUseTheDocumentEngineAndNativeTuiRuntime()
    {
        $view = new HtmlBuilder()->build('<!doctype html><div style="border:1px solid red"><input id="name" value="Ada"></div>');
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal);
        $renderer = $tui->getRenderer();
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertStringContainsString('Ada', AnsiUtils::stripAnsiCodes($terminal->getOutput()));
            $this->assertSame($renderer, $tui->getRenderer());
            $this->assertSame('Ada', $view->getSession()->getValue($view->getById('name')));
            $buffer = new CellBuffer(3, 1);
            $buffer->writeAnsiLines(['─┼─']);
            $buffer->joinBoxRow(0, []);
            $legacy = array_filter(get_declared_classes(), static fn (string $class): bool => str_starts_with($class, 'Symfony\\Component\\TuiHtml\\Css\\') || preg_match('/^Symfony\\\\Component\\\\TuiHtml\\\\Render\\\\(?:Renderer|FacadeRenderer|LayoutEngine|RenderContext|WidgetRendererInterface)$/', $class));
            $this->assertSame([], array_values($legacy));
            $duplicatePaintTypes = array_filter(get_declared_classes(), static fn (string $class): bool => \in_array($class, [
                'Symfony\\Component\\TuiHtml\\Style\\Style',
                'Symfony\\Component\\TuiHtml\\Style\\Color',
                'Symfony\\Component\\TuiHtml\\Style\\ColorType',
                'Symfony\\Component\\TuiHtml\\Style\\Gradient',
            ], true));
            $this->assertSame([], array_values($duplicatePaintTypes));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
