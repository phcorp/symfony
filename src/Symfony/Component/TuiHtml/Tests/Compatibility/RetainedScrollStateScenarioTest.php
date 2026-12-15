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
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedScrollStateScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalScrollingDrivesActualContainerStatesAndTimelines(string $fixture, Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertNull($session->getFocusedElement());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if ('css-container-scroll-state' === $fixture) {
            $scrolled = 'scrolled' === $variant;
            $box = $document->getElementById('box');
            $snap = $document->getElementById('snap');
            $this->assertSame([0.0, $scrolled ? 48.0 : 0.0], $session->getScroll($box));
            $this->assertSame([0.0, $scrolled ? 0.0 : 32.0], $session->getScroll($snap));
            $this->assertSame($scrolled ? 'red' : '#e5e5e5', $result->getComputedStyle($document->querySelector('.stuck'))['color']);
            $this->assertSame($scrolled ? '700' : '400', $result->getComputedStyle($document->querySelector('.stuck'))['font-weight']);
            $this->assertSame($scrolled ? '#e5e5e5' : 'cyan', $result->getComputedStyle($document->querySelector('.loose'))['color']);
            $this->assertSame('green', $result->getComputedStyle($document->querySelector('.more'))['color']);
            $this->assertSame($scrolled ? 'green' : '#e5e5e5', $result->getComputedStyle($document->querySelector('.back'))['color']);
            $this->assertSame($scrolled ? 'yellow' : '#e5e5e5', $result->getComputedStyle($document->querySelector('.dir'))['color']);
            $snapped = $document->querySelector('#snap p:nth-child('.($scrolled ? 1 : 3).')');
            $this->assertContains($snapped, $result->getScrollGeometry($snap)->snapped['y']);
            foreach ($document->querySelectorAll('#snap span') as $index => $span) {
                $this->assertSame($index === ($scrolled ? 0 : 2) ? 'magenta' : '#e5e5e5', $result->getComputedStyle($span)['color']);
            }
            $this->assertStringContainsString('stuck', $paint);
            $this->assertStringContainsString('Snapped item '.($scrolled ? 1 : 3), $paint);
        } else {
            $port = $document->getElementById('page');
            $geometry = $result->getScrollGeometry($port);
            $this->assertSame([0.0, 'end' === $variant ? $geometry->maxY : 48.0], $session->getScroll($port));
            $percentage = 1 + 99 * $geometry->offsetY / $geometry->maxY;
            foreach (['.bar', '.outside'] as $selector) {
                $this->assertEqualsWithDelta($percentage, (float) $result->getComputedStyle($document->querySelector($selector))['width'], .00000001);
            }
            $bar = $result->getBounds($document->querySelector('.bar'))[0];
            $this->assertSame($geometry->port->y, $bar->y);
            foreach (['.item' => 0.0, '.named' => 16.0] as $selector => $insetEnd) {
                $element = $document->querySelector($selector);
                $bounds = $result->getBounds($element)[0];
                $progress = max(0.0, min(1.0, ($geometry->port->y + $geometry->port->height - $insetEnd - $bounds->y) / ($geometry->port->height - $insetEnd + $bounds->height)));
                $channel = (int) round(255 * $progress);
                $this->assertSame(\sprintf('#%02x%02x%02x', $channel, $channel, $channel), $result->getComputedStyle($element)['color']);
            }
            $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, 80, [229, 229, 229], [0, 0, 0]);
            $this->assertSame([0, 255, 255], $cells[1][1][2]);
            $this->assertFalse($session->isAnimating());
            $this->assertStringContainsString('end' === $variant ? 'ten' : (Density::Regular === $density ? 'a view timeline' : 'a named one'), $paint);
            $this->assertStringContainsString('no scrolling sideways', $paint);
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-container-scroll-state', 'css-scroll-timeline'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['scroll'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }
}
