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

final class RetainedAnimationScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalActionsAtTimeZeroAndExplicitlyAdvancedFrames(string $fixture, Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $metrics = new TerminalTextMeasurer(8, 16);
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(480, 1280, $metrics, new ResourceLoader(), null, null, [], '', ['default' => '#e5e5e5'], WordListHyphenator::forFixtures()));
        $media = new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16));
        $widget = new DocumentWidget($session, $metrics)->setMediaContext($media->withDensity($density));
        $context = new RenderContext(60, 80);
        $this->assertSame([], DocumentScenario::applyOptions($session, $widget, $context, $metrics, $options));
        $lines = $widget->render($context);
        $result = $session->render();
        $this->assertSame($document, $result->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertTrue($session->isAnimating());
        $this->assertNull($session->getTarget());
        $this->assertSame([], $session->getVisitedLinks());
        if ('css-starting-style' === $fixture) {
            $subject = $document->getElementById('tip');
            $paragraph = $document->querySelector('p');
            $this->assertSame($document->querySelector('button'), $session->getFocusedElement());
            $this->assertCount(1, $result->getBounds($subject));
            $this->assertSame('#374151', $result->getComputedStyle($subject)['color']);
            $this->assertSame('#111827', $result->getComputedStyle($subject)['background-color']);
            $this->assertSame('#4b5563', $result->getComputedStyle($paragraph)['color']);
            $this->assertStringContainsString('Fading in', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            self::assertPaintColor($lines, [75, 85, 99]);
        } elseif ('css-transition' === $fixture) {
            $subject = $document->getElementById('save');
            $this->assertSame($subject, $session->getFocusedElement());
            $this->assertSame('#9ca3af', $result->getComputedStyle($subject)['color']);
            $this->assertStringContainsString('[ Save ]', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            self::assertPaintColor($lines, [156, 163, 175]);
        } elseif ('css-interpolate-size' === $fixture) {
            $subject = $document->querySelector('.box');
            $this->assertNull($session->getFocusedElement());
            $this->assertSame('32px', $result->getComputedStyle($subject)['height']);
            $this->assertSame(32., $result->getBounds($subject)[0]->height);
            $this->assertStringContainsString('┌', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            $this->assertStringNotContainsString('four', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        } else {
            $subject = $document->getElementById('tag');
            $this->assertNull($session->getFocusedElement());
            $this->assertSame('#9ca3af', $result->getComputedStyle($subject)['--accent']);
            $this->assertSame('#4b5563', $result->getComputedStyle($subject)['--frame']);
            $this->assertSame('#f59e0b', $result->getComputedStyle($document->querySelector('.card'))['--frame']);
            $this->assertSame('#22d3ee', $result->getComputedStyle($document->querySelector('p'))['color']);
            self::assertPaintColor($lines, [156, 163, 175]);
            self::assertPaintColor($lines, [34, 211, 238]);
        }
        $session->advance(.15);
        $middleLines = $widget->render($context);
        $middle = $session->render();
        $this->assertTrue($session->isAnimating());
        if ('css-interpolate-size' === $fixture) {
            $this->assertSame(Density::Regular === $density ? 144. : 80., $middle->getBounds($subject)[0]->height);
            $this->assertStringContainsString('two', AnsiUtils::stripAnsiCodes(implode("\n", $middleLines)));
        } else {
            $this->assertNotSame($result->getComputedStyle($subject)['color'], $middle->getComputedStyle($subject)['color']);
        }
        $session->advance(.85);
        $finalLines = $widget->render($context);
        $final = $session->render();
        $this->assertFalse($session->isAnimating());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($subject, $document->querySelector('css-starting-style' === $fixture ? '#tip' : ('css-transition' === $fixture ? '#save' : ('css-interpolate-size' === $fixture ? '.box' : '#tag'))));
        if ('css-interpolate-size' === $fixture) {
            $this->assertSame('auto', $final->getComputedStyle($subject)['height']);
            $this->assertSame(Density::Regular === $density ? 176. : 96., $final->getBounds($subject)[0]->height);
            foreach (['one', 'two', 'three', 'four'] as $text) {
                $this->assertStringContainsString($text, AnsiUtils::stripAnsiCodes(implode("\n", $finalLines)));
            }
        } elseif ('css-property' === $fixture) {
            $this->assertSame('#f472b6', $final->getComputedStyle($subject)['--accent']);
            $this->assertSame('#f472b6', $final->getComputedStyle($subject)['color']);
            $this->assertSame('#4b5563', $final->getComputedStyle($subject)['--frame']);
            self::assertPaintColor($finalLines, [244, 114, 182]);
        } else {
            $this->assertSame('#ffffff', $final->getComputedStyle($subject)['color']);
            $this->assertSame('css-transition' === $fixture ? '#2563eb' : '#1f2937', $final->getComputedStyle($subject)['background-color']);
            self::assertPaintColor($finalLines, [255, 255, 255]);
            if ('css-starting-style' === $fixture) {
                $this->assertSame('#e5e7eb', $final->getComputedStyle($paragraph)['color']);
            }
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-starting-style', 'css-transition', 'css-interpolate-size', 'css-property'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['keys']) || isset($options['focus']) || isset($options['hover'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }

    private static function assertPaintColor(array $lines, array $color): void
    {
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, 80, [229, 229, 229], [0, 0, 0]);
        $foregrounds = [];
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if ('' !== trim($cell[0])) {
                    $foregrounds[] = $cell[1];
                }
            }
        }
        self::assertContains($color, $foregrounds);
    }
}
