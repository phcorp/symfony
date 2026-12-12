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

final class RetainedNavigationScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalTargetHistoryAndLinkFocusActions(string $fixture, Density $density, string $variant, array $options)
    {
        [$document, $session, $paint, $cells] = $this->runOriginal($fixture, $density, $options);
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        if ('css-target' === $fixture) {
            // Tab from a nonfocusable paragraph reaches the first link in Chrome.
            // The retired wrapper oracle reached Usage instead; its frame is retained.
            $targetId = match ($variant) {
                'targeted' => 'usage', 'followed' => 'install', default => null,
            };
            self::assertSame(null === $targetId ? null : $document->getElementById($targetId), $session->getTarget());
            // The embedding retains link focus after following; Chrome moves it to BODY.
            self::assertSame('targeted' === $variant ? null : $document->querySelector('a[href="#install"]'), $session->getFocusedElement());
            self::assertSame('followed' === $variant ? ['#install'] : [], $session->getVisitedLinks());
            foreach (['install', 'usage'] as $id) {
                self::assertSame($id === $targetId ? '#fbbf24' : '#e5e5e5', $result->getComputedStyle($document->getElementById($id))['color']);
            }
            $arrows = array_values(array_filter($operations, static fn (array $op) => 'text' === $op['type'] && '▸ ' === $op['text']));
            self::assertCount(null === $targetId ? 0 : 1, $arrows);
            if (null !== $targetId) {
                self::assertSame('#fbbf24', $arrows[0]['color']);
                self::assertStringContainsString('▸ '.ucfirst($targetId), $paint);
            }
            $scroll = $result->getScrollGeometry($document->querySelector('.page'));
            if (null !== $targetId && Density::Regular === $density) {
                self::assertSame(16.0, $result->getBounds($document->getElementById($targetId))[0]->y - $scroll->port->y);
            }
            self::assertSame(0.0, $scroll->offsetX);
            self::assertSame('targeted' === $variant && Density::Regular === $density ? 64.0 : 0.0, $scroll->offsetY);
        } elseif ('css-visited' === $fixture) {
            self::assertSame(['/guide', 'https://symfony.com'], $session->getVisitedLinks());
            self::assertNull($session->getFocusedElement());
            self::assertNull($session->getTarget());
            foreach ($document->querySelectorAll('a') as $link) {
                self::assertSame('/reference' === $link->getAttribute('href') ? 'cyan' : 'magenta', $result->getComputedStyle($link)['color']);
            }
            self::assertSame(3, substr_count($paint, '✓'));
            self::assertStringContainsString('guide ✓', $paint);
            self::assertStringContainsString('symfony.com ✓', $paint);
            self::assertStringNotContainsString('reference ✓', $paint);
        } else {
            $docs = $document->querySelector('a[href="/docs"]');
            $blog = $document->querySelector('a[href="/blog"]');
            self::assertSame($docs, $session->getFocusedElement());
            self::assertSame([], $session->getVisitedLinks());
            self::assertNull($session->getTarget());
            self::assertSame('black', $result->getComputedStyle($docs)['color']);
            self::assertSame('yellow', $result->getComputedStyle($docs)['background-color']);
            self::assertSame('#e5e5e5', $result->getComputedStyle($blog)['color']);
            self::assertSame('the docs', self::textOnBackground($cells, [255, 255, 0]));
            self::assertStringContainsString('the docs', $paint);
            self::assertStringContainsString('the blog', $paint);
            self::assertContains('yellow', array_column(array_filter($operations, static fn (array $op) => 'rectangle' === $op['type']), 'color'));
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-target', 'css-visited', 'css-link-focus'] as $fixture) {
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
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());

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
