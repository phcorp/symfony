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

final class RetainedHighlightScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalTextFragmentsAndHighlightsKeepTheirExactMatchedTextAndPaint(string $fixture, Density $density, string $variant, array $options)
    {
        [$document, $session, $paint, $cells] = $this->runOriginal($fixture, $density, $options);
        $this->assertNull($session->getFocusedElement());
        if ('css-target-text' === $fixture) {
            $this->assertSame($document->querySelector('styled' === $variant ? 'p.styled' : 'p'), $session->getTarget());
        } else {
            $this->assertNull($session->getTarget());
        }
        $this->assertSame([], $session->getVisitedLinks());
        $operations = $session->render()->getDisplayList()->getOperations();
        $text = array_values(array_filter($operations, static fn (array $op) => 'text' === $op['type']));
        $rectangles = array_values(array_filter($operations, static fn (array $op) => 'rectangle' === $op['type']));
        if ('css-target-text' === $fixture) {
            $styled = 'styled' === $variant;
            $matched = array_values(array_filter($text, static fn (array $op) => ($styled ? '#ffffff' : '#000000') === $op['color']));
            $this->assertSame($styled ? 'lazy dog' : 'brown fox', implode('', array_column($matched, 'text')));
            $this->assertSame($styled ? 'lazy dog' : 'brown fox', self::textOnBackground($cells, $styled ? [14, 165, 233] : [255, 255, 0]));
            $this->assertSame($styled ? ['lazy ', 'dog'] : ['brown', ' ', 'fox'], array_column($matched, 'text'));
            $this->assertSame($styled ? ['underline', 'underline'] : ['none', 'none', 'none'], array_column($matched, 'text-decoration-line'));
            $this->assertSame($styled ? 64.0 : 72.0, array_sum(array_column($rectangles, 'width')));
            foreach ($rectangles as $rectangle) {
                $this->assertSame($styled ? '#0ea5e9' : '#ffff00', $rectangle['color']);
            }
            $this->assertStringContainsString('The brown hen', $paint);
            $this->assertStringContainsString('again.', $paint);
        } else {
            $matched = array_values(array_filter($text, static fn (array $op) => '#000000' === $op['color']));
            $this->assertSame(['needle', 'needle', 'Needle', 'Needle'], array_column($matched, 'text'));
            $this->assertSame([700, 400, 700, 700], array_column($matched, 'font-weight'));
            foreach (['#f97316' => 240.0, '#facc15' => 48.0] as $color => $width) {
                $this->assertSame($width, array_sum(array_column(array_filter($rectangles, static fn (array $op) => $color === $op['color']), 'width')));
            }
            $this->assertSame('the needlethe Needlethe Needle', self::textOnBackground($cells, [249, 115, 22]));
            $this->assertSame('needle', self::textOnBackground($cells, [250, 204, 21]));
            $haystack = array_values(array_filter($text, static fn (array $op) => 'haystack' === $op['text']));
            $this->assertCount(1, $haystack);
            $this->assertSame('#0ea5e9', $haystack[0]['color']);
            $this->assertStringContainsString('Find the needle', $paint);
            $this->assertStringContainsString('Across elements:', $paint);
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-target-text', 'css-highlight'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['target']) || isset($options['keys']) || isset($options['visited']) || isset($options['highlight'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }

    private function runOriginal(string $fixture, Density $density, array $options): array
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), (int) ($options['columns'] ?? 60), (int) ($options['rows'] ?? 80), $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());

        return [$document, $session, AnsiUtils::stripAnsiCodes(implode("\n", $lines)), TerminalCellSnapshot::normalize(implode("\r\n", $lines), (int) ($options['columns'] ?? 60), (int) ($options['rows'] ?? 80), [229, 229, 229], [0, 0, 0])];
    }

    private static function textOnBackground(array $rows, array $color): string
    {
        $text = '';
        foreach ($rows as $cells) {
            foreach ($cells as $cell) {
                if ($color === $cell[2]) {
                    $text .= $cell[0];
                }
            }
        }

        return $text;
    }
}
