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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\WordListHyphenator;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class RetainedScrollScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalCoordinatesKeepTheirSemanticOwnerAndScrollOnlyTheirTarget(string $fixture, Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $metrics = new TerminalTextMeasurer(8, 16);
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(480, 1280, $metrics, new ResourceLoader(), null, null, [], '', ['default' => '#e5e5e5'], WordListHyphenator::forFixtures()));
        $widget = (new DocumentWidget($session, $metrics))->setMediaContext(new MediaContext(60, 80, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)))->setDensity($density);
        $context = new RenderContext(60, 80);
        $widget->render($context);
        $buttons = 'css-scroll-button' === $fixture;
        $first = $document->querySelector($buttons ? '.list' : '#carousel');
        $second = $document->querySelector($buttons ? '.row' : '#toc');
        foreach (array_filter(explode(',', $options['click'] ?? '')) as $coordinate) {
            [$row, $column] = array_map('intval', explode(':', $coordinate));
            $hit = $session->render()->getScrollControlAt($column * 8, $row * 16);
            if ($buttons && 'right' === $variant && Density::Regular === $density) {
                self::assertNull($hit);
                self::assertSame($second, $session->render()->hitTest($column * 8, $row * 16));
            } else {
                self::assertNotNull($hit);
                self::assertFalse($hit['disabled']);
                self::assertSame($buttons ? ('right' === $variant ? $second : $first) : ('marker' === $variant ? $second : $first), $hit['element']);
                self::assertSame($buttons ? ('right' === $variant ? 'right' : 'down') : 'marker', $hit['action']);
                if (!$buttons) {
                    self::assertSame($document->querySelector('marker' === $variant ? '#toc h3:nth-of-type(2)' : '#carousel p:last-child'), $hit['target']);
                }
            }
            DocumentScenario::applyOptions($session, $widget, $context, $metrics, ['click' => $coordinate]);
        }
        if (isset($options['scroll'])) {
            DocumentScenario::applyOptions($session, $widget, $context, $metrics, ['scroll' => $options['scroll']]);
        }
        $result = $session->render();
        $a = $result->getScrollGeometry($first);
        $b = $result->getScrollGeometry($second);
        self::assertSame(0.0, $a->offsetX);
        self::assertSame($buttons ? match ($variant) {
            'down' => 16.0, 'end' => 96.0, default => 0.0,
        } : ('last' === $variant ? 64.0 : 0.0), $a->offsetY);
        self::assertSame($buttons && 'right' === $variant && Density::Condensed === $density ? 184.0 : 0.0, $b->offsetX);
        self::assertSame($buttons || 'last' === $variant ? 0.0 : ('scrolled' === $variant ? 48.0 : (Density::Regular === $density ? 96.0 : 48.0)), $b->offsetY);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertNull($session->getFocusedElement());
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $widget->render($context)));
        self::assertStringContainsString($buttons ? ('end' === $variant ? (Density::Regular === $density ? 'four' : 'seven') : ('down' === $variant && Density::Condensed === $density ? 'two' : 'one')) : ('last' === $variant ? 'Slide four' : 'Slide one'), $paint);
        if (!$buttons) {
            self::assertStringContainsString('last' === $variant ? '○ ○ ○ ●' : '● ○ ○ ○', $paint);
            self::assertStringContainsString('marker' === $variant ? 'Usage' : 'Intro', $paint);
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-scroll-button', 'css-scroll-marker'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['click']) || isset($options['scroll'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }
}
