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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeForegroundPolicyTest extends TestCase
{
    #[DataProvider('provideCallerProfiles')]
    public function testDefaultForegroundUsesTheCallerTerminalProfile(array $colors, string $expected, ColorScheme $scheme)
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, $colors);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $view->getRoot()->setMediaContext(new MediaContext($scheme));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame($expected, $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCallerProfiles(): iterable
    {
        foreach ([ColorScheme::Dark, ColorScheme::Light] as $scheme) {
            yield $scheme->value.' builtin' => [[], '#e5e5e5', $scheme];
            yield $scheme->value.' configured default' => [['default' => '#123456'], '#123456', $scheme];
            yield $scheme->value.' explicit canvas' => [['canvastext' => '#654321'], '#654321', $scheme];
            yield $scheme->value.' both' => [['default' => '#123456', 'canvastext' => '#654321'], '#654321', $scheme];
        }
    }

    public function testNativeParentForegroundMutationClearAndRestoreRefreshTheFrame()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['default' => '#123456', 'canvastext' => '#654321']);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $paragraph = $view->getById('p');
            $this->assertSame('#654321', $session->render()->getComputedStyle($paragraph)['color']);
            foreach ([['red', '#cd0000'], ['', '#654321'], ['red', '#cd0000'], ['blue', '#0000ee']] as [$color, $expected]) {
                $host->setStyle('' === $color ? null : new Style()->withColor($color));
                $tui->requestRender();
                $tui->processRender();
                $this->assertSame($expected, $session->render()->getComputedStyle($paragraph)['color']);
                $this->assertSame($paragraph, $view->getById('p'));
                $result = $session->render();
                $tui->requestRender();
                $tui->processRender();
                $this->assertSame($result, $session->render());
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testAuthoredHtmlBodyAndInlineColorsWinOverTheNativeParent()
    {
        foreach (['html{color:red}' => 'red', 'body{color:white}' => 'white', 'p{color:blue}' => 'blue', 'p{color:red!important}' => 'red'] as $css => $expected) {
            $view = new HtmlBuilder()->build('<style>p{margin:0}'.$css.'</style><p id="p">A<span>B</span></p>');
            $host = new ContainerWidget();
            $host->setStyle(new Style()->withColor('green'));
            $tui = new Tui(null, new VirtualTerminal(20, 5));
            $tui->add($host);
            $view->mount($tui, $host);
            try {
                $tui->start();
                $tui->processRender();
                $result = $view->getSession()->render();
                $this->assertSame($expected, $result->getComputedStyle($view->getById('p'))['color']);
                $this->assertSame($expected, $result->getComputedStyle($view->querySelector('span'))['color']);
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    public function testExternalContextReplacesTheCallerColorProfile()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['default' => '#123456', 'old-only' => '#112233']);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $this->assertSame('#cd0000', $session->render()->getComputedStyle($view->getById('p'))['color']);
            $original = ['default' => '#654321', 'brand' => '#abcdef'];
            $previous = $session->getContext();
            $replacement = new RenderingContext(
                $previous->width,
                $previous->height,
                $previous->textMeasurer,
                $previous->resourceLoader,
                $previous->layoutMetrics,
                $previous->defaultFont,
                $previous->mediaFeatures,
                $previous->userAgentStylesheet,
                $original,
                $previous->hyphenator,
                $previous->replacedContentResolver,
                $previous->colorLookup,
                $previous->allowUnitlessLengths,
                $previous->stableMeasurements,
            );
            $session->setContext($replacement);
            $host->setStyle(null);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#654321', $session->render()->getComputedStyle($view->getById('p'))['color']);
            $this->assertSame('#abcdef', $session->getContext()->colors['brand']);
            $this->assertArrayNotHasKey('old-only', $session->getContext()->colors);
            $this->assertSame($previous->colorLookup, $session->getContext()->colorLookup);
            $host->setStyle(new Style()->withColor('red'));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#cd0000', $session->render()->getComputedStyle($view->getById('p'))['color']);
            $host->setStyle(null);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#654321', $session->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testExplicitSystemLookupRetainsItsIdentityAndPriority()
    {
        $lookup = static fn (string $name, string $scheme): ?array => 'canvastext' === strtolower($name) ? [[0x12 / 255, 0x34 / 255, 0x56 / 255], 1.0] : null;
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['canvastext' => '#654321'], null, null, $lookup);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame('#123456', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
            $this->assertSame($lookup, $view->getSession()->getContext()->colorLookup);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testManualRenderContextForegroundAndNativeParentsKeepTheirPriority()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['default' => '#123456']);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $host->add($view->getRoot());
        $renderer = new \Symfony\Component\Tui\Render\Renderer();
        $renderer->renderFrame($host, 20, 5);
        $this->assertSame('#cd0000', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        $view->getRoot()->setStyle(new Style()->withColor('blue'));
        $renderer->renderFrame($host, 20, 5);
        $this->assertSame('#0000ee', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        $view->getRoot()->setStyle(new Style()->withColor('default'));
        $renderer->renderFrame($host, 20, 5);
        $this->assertSame('#123456', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
    }

    public function testStableNativeForegroundReusesThePreparedFrame()
    {
        $calls = 0;
        $metrics = new TerminalTextMeasurer();
        $provider = static function (\Dom\Element $element, array $style) use (&$calls): null {
            ++$calls;

            return null;
        };
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['canvastext' => '#654321'], null, $provider);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            $count = $calls;
            $this->assertGreaterThan(0, $count);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($count, $calls);
            $this->assertSame($result, $view->getSession()->render());
            $this->assertSame($provider, $context->replacedContentResolver);
            $host->setStyle(new Style()->withColor('red'));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($count, $calls);
            $this->assertSame($result, $view->getSession()->render());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testReferencedCallerAliasIsNotRewrittenByNativeForeground()
    {
        $canvas = '#654321';
        $colors = ['canvastext' => &$canvas];
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, $colors);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame('#654321', $canvas);
            $this->assertSame('#654321', $context->colors['canvastext']);
            $this->assertSame('#cd0000', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
            $host->setStyle(null);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#654321', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testAttachedParentUsesResolvedNativeThemeRules()
    {
        $view = new HtmlBuilder()->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->addStyleSheet(new StyleSheet(['.native-red' => new Style()->withColor('red')]));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $host->addStyleClass('native-red');
            $tui->requestRender();
            $tui->processRender();
            $this->assertNull($host->getStyle());
            $this->assertSame('#cd0000', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
            $host->removeStyleClass('native-red');
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#e5e5e5', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testRemountUsesTheCurrentParentWithoutLosingTheCallerProfile()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['default' => '#123456']);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        try {
            $tui->start();
            $view->mount($tui, $host);
            $tui->processRender();
            $this->assertSame('#cd0000', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
            $view->unmount();
            $this->assertNull($view->getRoot()->getContext());
            $host->setStyle(null);
            $view->mount($tui, $host);
            $tui->processRender();
            $this->assertSame('#123456', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testViewportContextCopiesDoNotCaptureTheAdaptedParentColorAsCallerFallback()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 80, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['default' => '#123456']);
        $view = new HtmlBuilder($context)->build('<p id="p" style="margin:0">A</p>');
        $host = new ContainerWidget();
        $host->setStyle(new Style()->withColor('red'));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($host);
        $view->mount($tui, $host);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $this->assertSame('#cd0000', $session->render()->getComputedStyle($view->getById('p'))['color']);
            $session->setContext($session->getContext()->withViewport(160, 80));
            $tui->processRender();
            $host->setStyle(null);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#123456', $session->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
