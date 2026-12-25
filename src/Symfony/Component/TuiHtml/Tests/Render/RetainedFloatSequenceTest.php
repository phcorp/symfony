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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Render\ScreenWriter;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFloatSequenceTest extends TestCase
{
    #[DataProvider('backgrounds')]
    public function testLinkCursorSurvivesFloatComposition(Density $density, string $background)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="'.$background.'"><div style="float: left; width: 3ch; height: 3">F</div><p id="p" style="margin: 0">see <a href="https://example.com">this</a> link</p></div>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $link = $view->querySelector('a');
        $this->assertNotNull($link);
        $tui = new Tui(null, new VirtualTerminal(30, 6));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $tui->setFocus($view->getRoot());
            $view->getSession()->focus($link);
            $tui->processRender();
            $lines = $view->getRoot()->render(new RenderContext(30, 6));
            $this->assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, implode('', $lines));
            $this->assertSame(1, substr_count(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX));
            $this->assertSame(8, AnsiUtils::visibleWidth(substr($lines[0], 0, strpos($lines[0], AnsiUtils::CURSOR_MARKER_PREFIX))));
            $this->assertSame($link, $view->getSession()->getFocusedElement());
            $this->assertSame('https://example.com', $view->getHrefAt(0, 8));
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $tui->setFocus(null);
            $this->assertStringNotContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, implode('', $view->getRoot()->render(new RenderContext(30, 6))));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('backgrounds')]
    public function testScaledTextSurvivesFloatComposition(Density $density, string $background)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="'.$background.'"><div style="float: left; width: 3ch; height: 4">F</div><h1 style="margin: 0; font-size: 2em">Big</h1></div>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withTextSizing(true));
        $source = $view->getDocument()->saveHtml();
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal);
        $tui->setFrameWriter(new ScreenWriter($tui->getTerminal()));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $lines = $view->getRoot()->render(new RenderContext(30, 8));
            $this->assertStringContainsString("\x1b_pi:s;", implode('', $lines));
            preg_match_all('/\x1b_pi:s;([^\x07]*)\x07/', implode('', $lines), $matches);
            $glyphs = [];
            foreach ($matches[1] as $payload) {
                preg_match('/\x1b]66;s=2;([^\x07]*)\x07/', base64_decode($payload, true), $glyph);
                $this->assertArrayHasKey(1, $glyph);
                $glyphs[] = $glyph[1];
            }
            $this->assertSame(['B', 'i', 'g'], $glyphs);
            $this->assertStringContainsString("\x1b]66;s=2;", $terminal->consumeOutput());
            $text = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame(['F', 'Big'], array_column($text, 'text'));
            $this->assertSame([16.0, 32.0], array_column($text, 'font-size'));
            foreach ($text as $operation) {
                $this->assertStringNotContainsString("\x1b", $operation['text']);
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function backgrounds(): iterable
    {
        foreach (['spacious' => Density::Regular, 'condensed' => Density::Condensed] as $label => $density) {
            yield $label.' none' => [$density, ''];
            yield $label.' a background' => [$density, 'background: blue'];
        }
    }
}
