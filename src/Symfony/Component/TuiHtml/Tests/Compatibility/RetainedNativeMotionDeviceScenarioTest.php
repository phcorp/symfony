<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedNativeMotionDeviceScenarioTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalReducedMotionVariantUsesActualMountedNativeContent(Density $density)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/widgets.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$name, $actual]) {
            if ('reduced-motion' === $name) {
                $options = $actual;
            }
        }
        $this->assertSame(['reduced-motion' => '1'], $options);
        // Original capture is at t=0. The explicit later tick below independently proves motion policy.
        foreach ([$options, []] as $mediaOptions) {
            $reduced = isset($mediaOptions['reduced-motion']);
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
            $source = $document->saveHtml();
            $metrics = new TerminalTextMeasurer();
            $view = (new HtmlBuilder(new RenderingContext(480, 1280, $metrics, null, null, null, [], '', ['default' => '#e5e5e5']), new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics))->build($document);
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, $reduced));
            $tui = new Tui(null, $terminal = new VirtualTerminal(60, 80));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $screen = new ScreenBuffer(60, 80);
                $screen->write($terminal->consumeOutput());
                $before = $screen->getScreen();
                $loaderElement = $document->querySelector('tui-loader');
                $loader = $view->getNativeContentRegistry()->getWidget($loaderElement);
                $this->assertInstanceOf(LoaderWidget::class, $loader);
                $this->assertSame($document, $view->getDocument());
                $this->assertSame($loaderElement, $view->querySelector('tui-loader'));
                $this->assertSame($source, $document->saveHtml());
                $this->assertStringContainsString('Loading', $before);
                $this->assertStringContainsString('⠋', $before);
                $this->assertStringContainsString('Markdown', $before);
                $this->assertStringContainsString('first tab content', $before);
                $this->assertStringContainsString('second tab content', $before);
                $this->assertNull($view->getNativeContentRegistry()->getWidget($document->querySelector('tui-tabs')));
                $markdown = $view->getNativeContentRegistry()->getWidget($document->querySelector('tui-markdown'));
                $this->assertInstanceOf(class_exists('League\CommonMark\Parser\MarkdownParser') && class_exists('Tempest\Highlight\Highlighter') ? \Symfony\Component\Tui\Widget\MarkdownWidget::class : \Symfony\Component\Tui\Widget\TextWidget::class, $markdown);
                // Native widgets keep their own motion: the media of a document is its own
                $this->assertTrue($loader->tick(.16));
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $after = $screen->getScreen();
                $this->assertNotSame($before, $after);
                $this->assertStringContainsString('⠹', $after);
                $this->assertSame($source, $document->saveHtml());
                $this->assertSame($reduced ? 'reduce' : 'no-preference', $view->getSession()->getContext()->mediaFeatures['prefers-reduced-motion']);
                $this->assertSame(['value' => $density->value], $view->getSession()->getContext()->mediaFeatures['tui-density']);
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield [$density];
        }
    }
}
