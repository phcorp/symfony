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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;

#[RequiresPhpExtension('gd')]
final class NativeSvgRenderingTest extends TestCase
{
    public function testNaturalSvgViewportHintsPreserveTerminalTextLabels()
    {
        $rendered = NativeDocumentScenario::render('<!doctype html><svg width="160" height="32" viewBox="0 0 160 32"><text x="80" y="20" text-anchor="middle" font-size="16" fill="red">Label</text></svg>', []);
        $this->assertSame("        Label\n", AnsiUtils::stripAnsiCodes(str_replace('⟨', "\x1b[", $rendered)));
    }

    public function testUnboundFirstPaintReadsCssBeforeProducingPixelsAndKeepsNaturalMeasurements()
    {
        $view = (new HtmlBuilder())->build('<!doctype html><style>rect{fill:red}</style><svg id="s" width="40" height="16" viewBox="0 0 40 16"><rect width="40" height="16"/></svg>');
        $svg = $view->getById('s');
        $source = $view->getDocument()->saveHtml();
        $this->assertSame(40.0, $view->getSession()->render()->getBounds($svg)[0]->width);
        $this->assertStringContainsString('255;0;0', implode('', $view->getRoot()->render(new RenderContext(5, 1))));
        $this->assertSame(40.0, $view->getSession()->render()->getBounds($svg)[0]->width);
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public function testImplicitColorUsesTheTerminalCanvasTextPolicy()
    {
        $view = (new HtmlBuilder())->build('<!doctype html><svg id="s" width="16" height="16" fill="currentColor"><rect width="16" height="16"/></svg>');
        $output = implode('', $view->getRoot()->render(new RenderContext(2, 1)));
        $this->assertStringContainsString('229;229;229', $output);
        $this->assertStringNotContainsString('255;255;255', $output);
        $view->getById('s')->setAttribute('style', 'color:white');
        $output = implode('', $view->getRoot()->render(new RenderContext(2, 1)));
        $this->assertStringContainsString('255;255;255', $output);
        $this->assertStringNotContainsString('229;229;229', $output);
    }

    public function testEligibleLabelsKeepUnicodeAndTheirPaintColor()
    {
        $output = NativeDocumentScenario::render('<svg width="160" height="32" viewBox="0 0 160 32"><text x="80" y="20" text-anchor="middle" font-size="16" fill="red">中文</text></svg>', ['columns' => 20, 'rows' => 2]);
        $this->assertStringContainsString('中文', $output);
        $this->assertStringContainsString('255;0;0', $output);
    }

    public function testCoveredClippedAndInappropriatelyScaledLabelsRemainPixels()
    {
        foreach ([
            '<text x="40" y="20" font-size="4">Label</text>',
            '<text x="40" y="20" font-size="64">Label</text>',
            '<text x="40" y="20" clip-path="url(#clip)">Label</text>',
            '<text x="40" y="20" opacity=".4">Label</text>',
            '<text x="40" y="20">Label</text><rect width="160" height="32"/>',
        ] as $content) {
            $output = NativeDocumentScenario::render('<svg width="160" height="32" viewBox="0 0 160 32"><defs><clipPath id="clip"><rect width="160" height="32"/></clipPath></defs>'.$content.'</svg>', ['columns' => 20, 'rows' => 2]);
            $this->assertStringNotContainsString('Label', $output, $content);
        }
    }

    public function testOverlappingLabelsKeepTheFirstWholeGrapheme()
    {
        $output = NativeDocumentScenario::render('<svg width="160" height="32" viewBox="0 0 160 32"><text x="40" y="20">First</text><text x="40" y="20">Later</text></svg>', ['columns' => 20, 'rows' => 2]);
        $this->assertStringContainsString('First', $output);
        $this->assertStringNotContainsString('Later', $output);
    }

    public function testLabelTextCannotIntroduceATerminalC1Sequence()
    {
        $output = NativeDocumentScenario::render('<svg width="160" height="32" viewBox="0 0 160 32"><text x="8" y="20">A'."\u{009b}".'31mBC</text></svg>', ['columns' => 20, 'rows' => 2]);
        $this->assertStringContainsString('A31mBC', $output);
        $this->assertStringNotContainsString("\u{009b}", $output);
    }

    public function testACharacterLabelDoesNotAlsoLeaveRasterizedTextBehind()
    {
        $output = NativeDocumentScenario::render('<svg width="320" height="64" viewBox="0 0 320 64"><text x="160" y="40" text-anchor="middle" font-size="32" fill="red">Label</text></svg>', ['columns' => 40, 'rows' => 4]);
        $this->assertSame("\n                  Label\n", AnsiUtils::stripAnsiCodes(str_replace('⟨', "\x1b[", $output)));
    }
}
