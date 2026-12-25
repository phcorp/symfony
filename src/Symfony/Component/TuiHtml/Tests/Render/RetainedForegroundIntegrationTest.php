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
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class RetainedForegroundIntegrationTest extends TestCase
{
    #[DataProvider('provideAuthoredColors')]
    public function testOriginalHtmlBodyAndInheritedColorsReachNativeCells(string $css, string $expected, array $rgb, ColorScheme $scheme, Density $density)
    {
        $view = new HtmlBuilder()->build('<style>p{margin:0}'.$css.'</style><p>A<span>B</span></p>');
        $view->getRoot()->setMediaContext((new MediaContext($scheme))->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal(20, 5);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            $this->assertSame($expected, $result->getComputedStyle($document->querySelector('p'))['color']);
            $this->assertSame($expected, $result->getComputedStyle($document->querySelector('span'))['color']);
            $cells = TerminalCellSnapshot::normalize($terminal->getOutput(), 20, 5);
            $this->assertSame(['A', $rgb], [$cells[0][0][0], $cells[0][0][1]]);
            $this->assertSame(['B', $rgb], [$cells[0][1][0], $cells[0][1][1]]);
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testCallerForegroundNativeOwnStyleAndThemeChangesRefreshTheSameDocument(Density $density)
    {
        $view = new HtmlBuilder(new RenderingContext(160, 80, null, null, null, null, [], null, ['default' => '#123456']))->build('<p id="p" style="margin:0">A</p>');
        $root = $view->getRoot();
        $root->setMediaContext((new MediaContext())->withDensity($density));
        $terminal = new VirtualTerminal(20, 5);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $paragraph = $view->getById('p');
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame('#123456', $view->getSession()->render()->getComputedStyle($paragraph)['color']);
            $root->setStyle(new Style()->withColor('blue'));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame('#0000ee', $view->getSession()->render()->getComputedStyle($paragraph)['color']);
            $root->setStyle(null);
            $session = $view->getSession();
            $previous = $session->getContext();
            $session->setContext(
                new RenderingContext(
                    $previous->width,
                    $previous->height,
                    $previous->textMeasurer,
                    $previous->resourceLoader,
                    $previous->layoutMetrics,
                    $previous->defaultFont,
                    $previous->mediaFeatures,
                    $previous->userAgentStylesheet,
                    ['default' => '#654321'],
                    $previous->hyphenator,
                    $previous->replacedContentResolver,
                    $previous->colorLookup,
                    $previous->allowUnitlessLengths,
                    $previous->stableMeasurements,
                ),
            );
            $tui->processRender();
            $this->assertSame('#654321', $session->render()->getComputedStyle($paragraph)['color']);
            $tui->addStyleSheet(new StyleSheet([DocumentWidget::class => new Style()->withColor('green')]));
            $tui->processRender();
            $this->assertSame('#00cd00', $session->render()->getComputedStyle($paragraph)['color']);
            $this->assertSame($paragraph, $view->getById('p'));
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testOriginalNativeParentFallbackStaysBelowAuthoredInlineColor(Density $density)
    {
        foreach (['' => '#cd0000', 'color:blue' => 'blue'] as $declaration => $expected) {
            $view = new HtmlBuilder(new RenderingContext(160, 80, null, null, null, null, [], null, ['default' => '#123456']))->build('<p style="margin:0;'.$declaration.'">A</p>');
            $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
            $host = new ContainerWidget();
            $host->setStyle(new Style()->withColor('red'));
            $tui = new Tui(null, new VirtualTerminal(20, 5));
            $tui->add($host);
            $view->mount($tui, $host);
            $source = $view->getDocument()->saveHtml();
            try {
                $tui->start();
                $tui->processRender();
                $this->assertSame($expected, $view->getSession()->render()->getComputedStyle($view->querySelector('p'))['color']);
                $this->assertSame($source, $view->getDocument()->saveHtml());
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    public static function provideAuthoredColors(): iterable
    {
        foreach (['' => ['#e5e5e5', [229, 229, 229]], 'html{color:red}' => ['red', [255, 0, 0]], 'body{color:blue}' => ['blue', [0, 0, 255]], 'body{color:green}p{color:inherit}' => ['green', [0, 128, 0]]] as $css => [$expected, $rgb]) {
            foreach ([ColorScheme::Dark, ColorScheme::Light] as $scheme) {
                foreach (Density::cases() as $density) {
                    yield $css.' '.$scheme->value.' '.$density->value => [$css, $expected, $rgb, $scheme, $density];
                }
            }
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }
}
