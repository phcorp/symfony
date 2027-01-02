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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\FilesystemResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\CollectingLogger;

final class HtmlBuilderRemainingDocumentTest extends TestCase
{
    public function testDefaultStylesSpaceTheBlocksUnlessReplacedByCallerStyles()
    {
        $this->assertSame(['', 'One', '', 'Two'], \array_slice(self::mountedLines(new HtmlBuilder(), '<p>One</p><p>Two</p>'), 0, 4));
        $ua = file_get_contents(\dirname(__DIR__, 2).'/Html/Resources/ua.css');
        $context = new RenderingContext(160, 96, null, null, null, null, [], $ua);
        $this->assertSame(['One', 'Two'], \array_slice(self::mountedLines(new HtmlBuilder($context), '<p>One</p><p>Two</p>'), 0, 2));
    }

    public function testUserAgentStylesAreIndependentOfOtherDocuments()
    {
        $builder = new HtmlBuilder();
        $first = $builder->build('<h2>a</h2>');
        $builder->build('<h2>b</h2>');
        $first->getRoot()->render(new RenderContext(20, 6));
        $this->assertSame('700', $first->getSession()->render()->getComputedStyle($first->querySelector('h2'))['font-weight']);
        $this->assertSame('a', $first->querySelector('h2')->textContent);
    }

    public function testRelativeBaseDoesNotInventAnAbsoluteHyperlink()
    {
        $view = (new HtmlBuilder())->build('<base href="/doc/"><p><a href="page.html">a</a></p>');
        $operations = $view->getSession()->render()->getDisplayList()->getOperations();
        $this->assertSame(['page.html'], array_values(array_unique(array_column($operations, 'href'))));
        $this->assertSame('page.html', $view->querySelector('a')->getAttribute('href'));
    }

    public function testInlineChildrenOfAFlexContainerRemainRealFlexItems()
    {
        $html = '<style>nav { display: flex } @media (max-width: 10ch) { .narrow { display: inline-flex } }</style>
            <nav><a href="https://symfony.com" class="home">Home</a> text run <b>bold</b><br></nav>
            <div class="narrow"><i>a</i><i>b</i></div>
            <div style="display: flex"><i>c</i><i>d</i></div>
            <div><i>stays</i> <i>inline</i></div>';
        foreach ([80, 8] as $columns) {
            $view = (new HtmlBuilder())->build($html);
            $view->getRoot()->setMediaContext(new MediaContext());
            $view->getRoot()->render(new RenderContext($columns, 12));
            $result = $view->getSession()->render();
            $nav = $view->querySelector('nav');
            $link = $nav->querySelector('a');
            $bold = $nav->querySelector('b');
            $this->assertSame('flex', $result->getComputedStyle($nav)['display']);
            $this->assertSame('https://symfony.com', $link->getAttribute('href'));
            $this->assertSame('home', $link->getAttribute('class'));
            $this->assertLessThan($result->getBounds($bold)[0]->x, $result->getBounds($link)[0]->x);
            $this->assertSame($result->getBounds($link)[0]->y, $result->getBounds($bold)[0]->y);
            $this->assertSame(8 === $columns ? 'inline-flex' : 'block', $result->getComputedStyle($view->querySelector('.narrow'))['display']);
            $styled = $view->querySelector('div[style]');
            $this->assertSame('flex', $result->getComputedStyle($styled)['display']);
            $this->assertCount(2, $styled->querySelectorAll('i'));
            $plain = $view->querySelector('body > div:last-child');
            $this->assertSame('inline', $result->getComputedStyle($plain->firstElementChild)['display']);
            $this->assertSame('inline', $result->getComputedStyle($plain->lastElementChild)['display']);
            if (80 === $columns) {
                $this->assertSame($result->getBounds($plain->firstElementChild)[0]->y, $result->getBounds($plain->lastElementChild)[0]->y);
            }
        }
    }

    public function testProgressRetainsItsFractionAndRenderedPercentage()
    {
        foreach (['<progress value="0.4"></progress>' => [0.4, 1.0, 0.4], '<progress value="3" max="12"></progress>' => [3.0, 12.0, 0.25], '<progress value=".25tail" max="1tail"></progress>' => [0.25, 1.0, 0.25], '<progress value="invalid"></progress>' => [0.0, 1.0, 0.0]] as $html => [$value, $max, $fraction]) {
            $view = (new HtmlBuilder())->build($html);
            $progress = $view->querySelector('progress');
            $model = NumericControl::progress($progress);
            $this->assertSame($value, $model['value']);
            $this->assertSame($max, $model['max']);
            $this->assertSame($fraction, $model['fraction']);
            $this->assertFalse($model['indeterminate']);
            $lines = $view->getRoot()->render(new RenderContext(30, 4));
            $this->assertStringContainsString($fraction * 100 .'%', AnsiUtils::stripAnsiCodes(implode('', $lines)));
        }
    }

    public function testMeterWithoutAValueKeepsZeroInsideANegativeRange()
    {
        $view = new HtmlBuilder()->build('<meter min="-1"></meter>');
        $lines = $view->getRoot()->render(new RenderContext(30, 4));
        $this->assertStringContainsString('50%', AnsiUtils::stripAnsiCodes(implode('', $lines)));
    }

    public function testIndeterminateProgressKeepsProducingFramesWithoutAStepCount()
    {
        $view = (new HtmlBuilder())->build('<progress></progress>');
        $lines = $view->getRoot()->render(new RenderContext(20, 4));
        $this->assertTrue(NumericControl::progress($view->querySelector('progress'))['indeterminate']);
        $this->assertStringNotContainsString('1', AnsiUtils::stripAnsiCodes(implode('', $lines)));
        $this->assertTrue($view->getSession()->isAnimating());
        $before = $view->getSession()->render()->getDisplayList()->getOperations();
        $view->getSession()->advance(.5);
        $this->assertNotSame($before, $view->getSession()->render()->getDisplayList()->getOperations());
        $progress = $view->querySelector('progress');
        $progress->setAttribute('value', 'invalid');
        $lines = $view->getRoot()->render(new RenderContext(20, 4));
        $this->assertFalse($view->getSession()->isAnimating());
        $this->assertStringContainsString('0%', AnsiUtils::stripAnsiCodes(implode('', $lines)));
        $progress->removeAttribute('value');
        $view->getRoot()->render(new RenderContext(20, 4));
        $this->assertTrue($view->getSession()->isAnimating());
    }

    public function testDetailsKeepTheirSummaryAndNativeOpenState()
    {
        $view = (new HtmlBuilder())->build('<details open aria-describedby="d"><summary>More <b>info</b></summary><p>a</p><p>b</p></details><p id="d">Extra</p>');
        $details = $view->querySelector('details');
        $this->assertTrue($details->hasAttribute('open'));
        $this->assertStringStartsWith('More ', $view->querySelector('summary')->textContent);
        $this->assertCount(2, $details->querySelectorAll('p'));
        $this->assertSame('Extra', $view->getById($details->getAttribute('aria-describedby'))->textContent);
        $view->getSession()->activate($view->querySelector('summary'));
        $this->assertFalse($details->hasAttribute('open'));
        $this->assertSame([], $view->getSession()->render()->getBounds($details->querySelector('p')));
        $closed = (new HtmlBuilder())->build('<details><p>a</p></details>');
        $this->assertFalse($closed->querySelector('details')->hasAttribute('open'));
        $this->assertStringContainsString('Details', AnsiUtils::stripAnsiCodes(implode('', $closed->getRoot()->render(new RenderContext(20, 4)))));
    }

    public function testLinkedStylesheetsKeepTheirSourceRelativeImportLocation()
    {
        $dir = sys_get_temp_dir().'/tui-html-'.bin2hex(random_bytes(4));
        mkdir($dir.'/styles', 0o777, true);
        file_put_contents($dir.'/styles/app.css', '@import "base.css"; p { font-weight: bold }');
        file_put_contents($dir.'/base.css', 'p { color: red }');
        $requests = [];
        $loader = new FilesystemResourceLoader([$dir.'/missing', $dir]);
        $resources = new ResourceLoader(static function (string $url) use (&$requests, $loader): string {
            $requests[] = $url;

            return $loader->load($url);
        });
        $html = '<link rel="stylesheet" href="/styles/app.css"><link rel="icon" href="x.ico"><link rel="stylesheet" href="nope.css"><p>a</p>';
        try {
            $view = (new HtmlBuilder(new RenderingContext(160, 96, null, $resources)))->build($html);
            $style = $view->getSession()->render()->getComputedStyle($view->querySelector('p'));
            $this->assertSame('700', $style['font-weight']);
            $this->assertContains('/styles/base.css', $requests);
            $this->assertContains('nope.css', $requests);
            $this->assertNotContains('x.ico', $requests);
            $this->assertNotSame('red', $style['color']);
            file_put_contents($dir.'/styles/base.css', 'p { color: red }');
            $fresh = (new HtmlBuilder(new RenderingContext(160, 96, null, $resources)))->build($html);
            $this->assertSame('red', $fresh->getSession()->render()->getComputedStyle($fresh->querySelector('p'))['color']);
            $logger = new CollectingLogger();
            (new CssParser($loader, $logger))->parse('@import "nope.css";');
            $this->assertTrue($logger->has('"nope.css" was not found'));
        } finally {
            foreach ([$dir.'/styles/app.css', $dir.'/base.css', $dir.'/styles/base.css'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($dir.'/styles');
            rmdir($dir);
        }
    }

    public function testUnavailableLinkedStylesheetsLeaveTheDocumentUsable()
    {
        $view = (new HtmlBuilder())->build('<link rel="stylesheet" href="app.css"><p>a</p>');
        $this->assertStringContainsString('a', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(20, 4)))));
        $logger = new CollectingLogger();
        (new CssParser(null, $logger))->parse('@import "app.css";');
        $this->assertTrue($logger->has('no stylesheet loader'));
    }

    public function testDensityRetainsSourceAttributesAndAppliesOnlyInItsScope()
    {
        $view = (new HtmlBuilder())->build('<style>p:condensed { color: red }</style><section data-density="condensed"><p>a</p></section><p>b</p>');
        $view->getRoot()->setMediaContext(new MediaContext());
        $view->getRoot()->render(new RenderContext(20, 8));
        $section = $view->querySelector('section');
        $this->assertSame('condensed', $section->getAttribute('data-density'));
        $result = $view->getSession()->render();
        $this->assertSame('red', $result->getComputedStyle($section->querySelector('p'))['color']);
        $this->assertNotSame('red', $result->getComputedStyle($view->querySelector('body > p'))['color']);
    }

    public function testCustomTabMarkupKeepsItsSourceWithoutConstructingNativeWidgets()
    {
        $view = (new HtmlBuilder())->build('<tui-tabs position="left"><section id="one" title="First"><p>1</p></section><section title="Second"><p>2</p></section></tui-tabs>');
        $tabs = $view->querySelector('tui-tabs');
        $this->assertSame('left', $tabs->getAttribute('position'));
        $this->assertSame(['First', 'Second'], \array_map(static fn (\Dom\Element $section): string => $section->getAttribute('title'), $view->querySelectorAll('tui-tabs > section')));
        $this->assertSame('one', $tabs->firstElementChild->getAttribute('id'));
        $this->assertNull($view->getNativeContentRegistry()->getWidget($tabs));
        $output = AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(20, 8))));
        $this->assertStringContainsString('1', $output);
        $this->assertStringContainsString('2', $output);
    }

    public function testNativeTabsConsumeExplicitDocumentMetadataAndRenderIndependentViews()
    {
        $tui = new Tui(null, $terminal = new VirtualTerminal(30, 8));
        $tabs = new \Symfony\Component\Tui\Widget\TabsWidget([], \Symfony\Component\Tui\Widget\TabPosition::Left);
        $tui->add($tabs);
        $builder = new HtmlBuilder();
        $first = $builder->build('<section id="one" title="First"><p>1</p></section>');
        $first->getRoot()->setId('one')->setLabel('First');
        $second = $builder->build('<section title="Second"><p>2</p></section>');
        $second->getRoot()->setLabel('Second');
        $first->mount($tui, $tabs);
        $second->mount($tui, $tabs);
        $this->assertSame(['First', 'Second'], \array_map(static fn (\Symfony\Component\Tui\Widget\TabItem $tab): string => $tab->getLabel(), $tabs->getTabs()));
        $this->assertSame('one', $tabs->getTabs()[0]->getId());
        $this->assertNotSame($first->getSession(), $second->getSession());
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer(30, 8);
            $screen->write($terminal->consumeOutput());
            $this->assertStringContainsString('1', $screen->getScreen());
            $tabs->setActiveTab(1);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $this->assertStringContainsString('2', $screen->getScreen());
        } finally {
            $tui->stop();
        }
    }

    public function testCustomColumnMarkupKeepsItsOriginalDomAttributes()
    {
        $view = (new HtmlBuilder())->build('<tui-columns><tui-column><p>a</p></tui-column></tui-columns>');
        $this->assertNull($view->querySelector('tui-columns')->getAttribute('class'));
        $this->assertNull($view->querySelector('tui-column')->getAttribute('class'));
        $this->assertSame('a', $view->querySelector('tui-column p')->textContent);
        $this->assertStringContainsString('a', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(20, 4)))));
    }

    private static function mountedLines(HtmlBuilder $builder, string $html): array
    {
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $builder->build($html)->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer(20, 6);
            $screen->write($terminal->getOutput());

            return \array_map('rtrim', explode("\n", $screen->getScreen()));
        } finally {
            $tui->stop();
        }
    }
}
