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
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class ThinHtmlViewTest extends TestCase
{
    public function testDefaultBuildKeepsOneNativeDocumentAndCoreSession()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><form id="f"><input id="field" name="name" value="Ada"></form>');
        $view = new HtmlBuilder()->build($document);
        self::assertInstanceOf(DocumentWidget::class, $view->getRoot());
        self::assertInstanceOf(RenderSession::class, $view->getSession());
        self::assertSame($document, $view->getDocument());
        self::assertSame($document->getElementById('field'), $view->getById('field'));
        self::assertSame([$view->getById('field')], $view->querySelectorAll('input'));
        $view->getSession()->setValue($view->getById('field'), 'Grace');
        self::assertSame(['name' => 'Grace'], $view->getSession()->submit($view->getById('f'))->values);
    }

    public function testLookupFindsAReplacementWithTheSameId()
    {
        $view = new HtmlBuilder()->build('<!doctype html><div id="host"><input id="field" value="before"></div>');
        $old = $view->getById('field');
        $view->getById('host')->innerHTML = '<input id="field" value="after">';
        $replacement = $view->querySelector('input');
        self::assertNotSame($old, $replacement);
        self::assertSame($replacement, $view->getById('field'));
        self::assertSame('after', $view->getSession()->getValue($replacement));
    }

    public function testMountUsesExistingRendererAndKeepsNativeSiblingsAndViewsIndependent()
    {
        $builder = new HtmlBuilder();
        $a = $builder->build('<p id="same" style="margin:0">A</p>');
        $b = $builder->build('<p id="same" style="margin:0">B</p>');
        self::assertNotSame($a->getSession(), $b->getSession());
        self::assertNotSame($a->getNativeContentRegistry(), $b->getNativeContentRegistry());
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(30, 8), null, null, $renderer);
        $host = new ContainerWidget();
        $sibling = new TextWidget('SIBLING');
        $tui->add($host);
        $tui->add($sibling);
        $a->mount($tui, $host);
        $b->mount($tui, $host);
        self::assertSame($renderer, $tui->getRenderer());
        $tui->start();
        try {
            $tui->processRender();
            self::assertNotNull($tui->getWidgetRect($a->getRoot()));
            self::assertNotNull($tui->getWidgetRect($b->getRoot()));
            $a->unmount();
            self::assertSame([$b->getRoot()], $host->all());
            $a->mount($tui, $host);
            self::assertSame($renderer, $tui->getRenderer());
        } finally {
            $a->unmount();
            $b->unmount();
            $tui->stop();
        }
    }

    public function testProvidedResourceAndContextFactsArePreserved()
    {
        $loader = new ResourceLoader(static fn (string $url) => 'p{color:rgb(1,2,3)}');
        $context = new RenderingContext(160, 64, new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), $loader, null, new \Symfony\Component\HtmlRenderer\Font\FontStyle(), [], 'p{margin:0}', ['brand' => '#123456']);
        $view = new HtmlBuilder($context)->build('<link rel="stylesheet" href="theme.css"><p id="p">X</p>');
        self::assertSame($loader, $view->getSession()->getContext()->resourceLoader);
        self::assertSame(['brand' => '#123456'], $view->getSession()->getContext()->colors);
        self::assertSame($context->userAgentStylesheet, $view->getSession()->getContext()->userAgentStylesheet);
        self::assertSame('#010203', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
    }

    public function testCallerFontSurvivesTerminalViewportAdaptation()
    {
        foreach ([new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(8, 16), new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(16, 32)] as $metrics) {
            $font = new \Symfony\Component\HtmlRenderer\Font\FontStyle('CallerFont', 20, 24);
            $context = new RenderingContext(160, 64, null, null, null, $font, [], 'p{margin:0}');
            $view = new HtmlBuilder($context, new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics)->build('<p id="p">X</p>');
            self::assertSame($font, $view->getSession()->getContext()->defaultFont);
            $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(20, 8));
            self::assertSame($font, $view->getSession()->getContext()->defaultFont);
        }
    }

    public function testRegisteredNativeContentWinsAndCallerResolverRemainsFallback()
    {
        $seen = [];
        $provided = static function (\Dom\Element $element, array $style) use (&$seen) {
            $seen[] = $element->getAttribute('id');

            return new class implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
                public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
                {
                    return new \Symfony\Component\HtmlRenderer\Content\IntrinsicSize(48, 48, 16);
                }

                public function layout(float $width, float $height): \Symfony\Component\HtmlRenderer\Content\ContentLayout
                {
                    return new \Symfony\Component\HtmlRenderer\Content\ContentLayout(16, new \Symfony\Component\HtmlRenderer\Paint\DisplayList([['type' => 'text', 'text' => 'CALLER', 'x' => 0.0, 'y' => 0.0, 'width' => 48.0, 'height' => 16.0, 'baseline' => 12.8, 'font-size' => 16.0, 'color' => '#ffffff']]));
                }
            };
        };
        $resolver = static fn (\Dom\Element $element, array $style) => \in_array($element->getAttribute('id'), ['native', 'custom'], true) ? $provided($element, $style) : null;
        $context = new RenderingContext(320, 128, null, null, null, null, [], '*{margin:0}', [], null, $resolver);
        $view = new HtmlBuilder($context)->build('<app-native id="native"></app-native><app-custom id="custom"></app-custom>');
        $view->getNativeContentRegistry()->register($view->getById('native'), new TextWidget('NATIVE'));
        $lines = $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(40, 8));
        $text = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes(implode('', $lines));
        self::assertStringContainsString('NATIVE', $text);
        self::assertStringContainsString('CALLER', $text);
        self::assertNotContains('native', $seen);
        self::assertContains('custom', $seen);
    }
}
