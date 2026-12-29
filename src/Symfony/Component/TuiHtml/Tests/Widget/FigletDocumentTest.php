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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class FigletDocumentTest extends TestCase
{
    public function testNormalLineHeightUsesTheWholeFontBoxInBothDensitiesAndDeviceScales()
    {
        foreach ([16.0, 32.0] as $cellHeight) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                $m = new TerminalTextMeasurer(8, $cellHeight);
                $context = new RenderingContext(320, 16 * $cellHeight, $m, null, new TerminalLayoutMetrics($m), new FontStyle('monospace', 16, $cellHeight));
                $view = (new HtmlBuilder($context, new HtmlRenderer(), $m))->build('<style>p{margin:0}</style><p id="art" style="font-family:small">Hi</p><p id="after">After</p>');
                $root = $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
                $registry = new FontRegistry();
                $lines = $root->render(new RenderContext(40, 16, null, $registry));
                $result = $view->getSession()->render();
                $this->assertSame(5 * $cellHeight, $result->getBounds($view->getById('art'))[0]->height);
                $this->assertSame(5 * $cellHeight, $result->getBounds($view->getById('after'))[0]->y);
                $plain = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines);
                $this->assertSame(['  _  _   _', ' | || | (_)', ' | __ | | |', ' |_||_| |_|', '', 'After'], \array_slice($plain, 0, 6));
                $this->assertSame('Hi', $view->getById('art')->textContent);
            }
        }
    }

    public function testExplicitLineHeightDoesNotReserveTheWholeFigletInkBox()
    {
        $view = (new HtmlBuilder())->build('<style>p{margin:0}</style><p id="art" style="font-family:small;line-height:16px">Hi</p><p id="after">After</p>');
        $view->getRoot()->render(new RenderContext(40, 16));
        $result = $view->getSession()->render();
        $this->assertSame(16.0, $result->getBounds($view->getById('art'))[0]->height);
        $this->assertSame(16.0, $result->getBounds($view->getById('after'))[0]->y);
    }

    public function testReplacingARegisteredFontRecomputesGeometryWithoutChangingTheDocument()
    {
        $registry = new FontRegistry();
        $directory = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts';
        $registry->register('alias', $directory.'/small.flf');
        $view = (new HtmlBuilder())->build('<style>p{margin:0}</style><p id="art" style="font-family:alias">Hi</p><p id="after">After</p>');
        $root = $view->getRoot();
        $context = new RenderContext(40, 16, null, $registry);
        $firstLines = $root->render($context);
        $first = $view->getSession()->render();
        $this->assertSame(['  _  _   _', ' | || | (_)', ' | __ | | |', ' |_||_| |_|'], \array_slice(\array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $firstLines), 0, 4));
        $art = $view->getById('art');
        $this->assertSame(80.0, $first->getBounds($art)[0]->height);
        $this->assertSame($firstLines, $root->render($context));
        $this->assertSame($first, $view->getSession()->render());
        $registry->register('alias', $directory.'/mini.flf');
        $secondLines = $root->render($context);
        $second = $view->getSession()->render();
        $this->assertSame(['', ' |_|  o', ' | |  |'], \array_slice(\array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $secondLines), 0, 3));
        $this->assertNotSame($first, $second);
        $this->assertSame(64.0, $second->getBounds($art)[0]->height);
        $this->assertSame($art, $view->getById('art'));
        $this->assertSame('font-family:alias', $art->getAttribute('style'));
    }

    public function testTwoWidgetsDoNotChangeTheirSharedCallersFontProvider()
    {
        $metrics = new TerminalTextMeasurer();
        $font = new FontStyle('alias', 16, 16);
        $this->assertSame(16.0, $metrics->measure('Hi', new FontStyle('monospace', 16, 16))->width);
        $directory = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts';
        $firstRegistry = new FontRegistry();
        $secondRegistry = new FontRegistry();
        $firstRegistry->register('alias', $directory.'/small.flf');
        $secondRegistry->register('alias', $directory.'/mini.flf');
        $html = '<style>p{margin:0}</style><p id="art" style="font-family:alias;line-height:normal">Hi</p>';
        $first = (new HtmlBuilder(new RenderingContext(320, 256, $metrics), new HtmlRenderer(), $metrics))->build($html);
        $second = (new HtmlBuilder(new RenderingContext(320, 256, $metrics), new HtmlRenderer(), $metrics))->build($html);
        $firstContext = new RenderContext(40, 16, null, $firstRegistry);
        $secondContext = new RenderContext(40, 16, null, $secondRegistry);
        $first->getRoot()->render($firstContext);
        $firstResult = $first->getSession()->render();
        $second->getRoot()->render($secondContext);
        $secondResult = $second->getSession()->render();
        $this->assertSame(80.0, $firstResult->getBounds($first->getById('art'))[0]->height);
        $this->assertSame(64.0, $secondResult->getBounds($second->getById('art'))[0]->height);
        $this->assertSame(16.0, $metrics->measure('Hi', $font)->width);
        $first->getRoot()->render($firstContext);
        $this->assertSame($firstResult, $first->getSession()->render());
        $this->assertNotSame($metrics, $first->getSession()->getContext()->textMeasurer);
        $this->assertNotSame($first->getSession()->getContext()->textMeasurer, $second->getSession()->getContext()->textMeasurer);
    }

    public function testExistingCoreWordWrappingUsesWholeSourceGlyphAdvances()
    {
        $view = (new HtmlBuilder())->build('<style>p{margin:0}</style><p id="art" style="font-family:small;width:11ch">Hi Hi</p><p id="after">After</p>');
        $lines = $view->getRoot()->render(new RenderContext(40, 16));
        $result = $view->getSession()->render();
        $this->assertSame(160.0, $result->getBounds($view->getById('art'))[0]->height);
        $this->assertSame(160.0, $result->getBounds($view->getById('after'))[0]->y);
        $plain = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines);
        $this->assertSame($plain[0], $plain[5]);
        $this->assertSame($plain[3], $plain[8]);
        $this->assertSame('After', $plain[10]);
        $this->assertSame('Hi Hi', $view->getById('art')->textContent);
    }
}
