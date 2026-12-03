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
        self::assertSame(['reduced-motion' => '1'], $options);
        // Original capture is at t=0. The explicit later tick below independently proves motion policy.
        foreach (['original' => $options, 'normal-control' => []] as $profile => $mediaOptions) {
            $reduced = isset($mediaOptions['reduced-motion']);
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
            $source = $document->saveHtml();
            $metrics = new TerminalTextMeasurer();
            $view = (new HtmlBuilder(new RenderingContext(480, 1280, $metrics, null, null, null, [], '', ['default' => '#e5e5e5']), new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics))->build($document);
            $view->getRoot()->setMediaContext(new MediaContext(60, 80, ColorScheme::Dark, $density, false, false, $reduced))->setDensity($density);
            $tui = new Tui(null, $terminal = new VirtualTerminal(60, 80));
            $tui->setReducedMotion($reduced);
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $screen = new ScreenBuffer(60, 80);
                $screen->write($terminal->consumeOutput());
                $before = $screen->getScreen();
                $loaderElement = $document->querySelector('tui-loader');
                $loader = $view->getNativeContentRegistry()->getWidget($loaderElement);
                self::assertInstanceOf(LoaderWidget::class, $loader);
                self::assertSame('original' === $profile, $loader->getContext()->prefersReducedMotion());
                self::assertSame($document, $view->getDocument());
                self::assertSame($loaderElement, $view->querySelector('tui-loader'));
                self::assertSame($source, $document->saveHtml());
                self::assertStringContainsString('Loading', $before);
                self::assertStringContainsString('⠋', $before);
                self::assertStringContainsString('Markdown', $before);
                self::assertStringContainsString('first tab content', $before);
                self::assertStringContainsString('second tab content', $before);
                self::assertNull($view->getNativeContentRegistry()->getWidget($document->querySelector('tui-tabs')));
                $markdown = $view->getNativeContentRegistry()->getWidget($document->querySelector('tui-markdown'));
                self::assertInstanceOf(class_exists('League\CommonMark\Parser\MarkdownParser') && class_exists('Tempest\Highlight\Highlighter') ? \Symfony\Component\Tui\Widget\MarkdownWidget::class : \Symfony\Component\Tui\Widget\TextWidget::class, $markdown);
                self::assertSame(!$reduced, $loader->tick(.16));
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $after = $screen->getScreen();
                if ($reduced) {
                    self::assertSame($before, $after);
                } else {
                    self::assertNotSame($before, $after);
                    self::assertStringContainsString('⠹', $after);
                }
                self::assertSame($source, $document->saveHtml());
                self::assertSame($reduced ? 'reduce' : 'no-preference', $view->getSession()->getContext()->mediaFeatures['prefers-reduced-motion']);
                self::assertSame(['value' => $density->value], $view->getSession()->getContext()->mediaFeatures['tui-density']);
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
