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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

class RetainedGeneratedClearDocumentTest extends TestCase
{
    public function testGeneratedClearUsesTheCoreResolvedCustomProperty()
    {
        foreach (['both', 'var(--side)'] as $clear) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            try {
                $metrics = new TerminalTextMeasurer();
                $context = new RenderingContext(160, 160, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], '* { box-sizing: border-box }'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css'));
                $view = new HtmlBuilder($context)->build('<style>#target{--side:both}#target::before{content:"";display:block;clear:'.$clear.'}</style><div style="float:left;width:3ch;height:3">F</div><div id="target">Cleared</div>')->mount($tui);
                $source = $view->getDocument()->saveHtml();
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 10);
                $buffer->write($terminal->consumeOutput());
                $lines = \array_map('rtrim', explode("\n", $buffer->getScreen()));
                $this->assertSame('Cleared', $lines[3] ?? null, $clear);
                $this->assertSame(48.0, $view->getSession()->render()->getBounds($view->getById('target'), 'before')[0]->y);
                $this->assertSame($source, $view->getDocument()->saveHtml());
            } finally {
                $tui->stop();
            }
        }
    }
}
