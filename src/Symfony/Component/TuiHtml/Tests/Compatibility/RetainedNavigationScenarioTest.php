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
            $this->assertSame(null === $targetId ? null : $document->getElementById($targetId), $session->getTarget());
            // The embedding retains link focus after following; Chrome moves it to BODY.
            $this->assertSame('targeted' === $variant ? null : $document->querySelector('a[href="#install"]'), $session->getFocusedElement());
            $this->assertSame('followed' === $variant ? ['#install'] : [], $session->getVisitedLinks());
            foreach (['install', 'usage'] as $id) {
                $this->assertSame($id === $targetId ? '#fbbf24' : '#e5e5e5', $result->getComputedStyle($document->getElementById($id))['color']);
            }
            $arrows = array_values(array_filter($operations, static fn (array $op) => 'text' === $op['type'] && '▸ ' === $op['text']));
            $this->assertCount(null === $targetId ? 0 : 1, $arrows);
            if (null !== $targetId) {
                $this->assertSame('#fbbf24', $arrows[0]['color']);
                $this->assertStringContainsString('▸ '.ucfirst($targetId), $paint);
            }
            $scroll = $result->getScrollGeometry($document->querySelector('.page'));
            if (null !== $targetId && Density::Regular === $density) {
                $this->assertSame(16.0, $result->getBounds($document->getElementById($targetId))[0]->y - $scroll->port->y);
            }
            $this->assertSame(0.0, $scroll->offsetX);
            $this->assertSame('targeted' === $variant && Density::Regular === $density ? 64.0 : 0.0, $scroll->offsetY);
        } elseif ('css-visited' === $fixture) {
            $this->assertSame(['/guide', 'https://symfony.com'], $session->getVisitedLinks());
            $this->assertNull($session->getFocusedElement());
            $this->assertNull($session->getTarget());
            foreach ($document->querySelectorAll('a') as $link) {
                $this->assertSame('/reference' === $link->getAttribute('href') ? 'cyan' : 'magenta', $result->getComputedStyle($link)['color']);
            }
            $this->assertSame(3, substr_count($paint, '✓'));
            $this->assertStringContainsString('guide ✓', $paint);
            $this->assertStringContainsString('symfony.com ✓', $paint);
            $this->assertStringNotContainsString('reference ✓', $paint);
        } else {
            $docs = $document->querySelector('a[href="/docs"]');
            $blog = $document->querySelector('a[href="/blog"]');
            $this->assertSame($docs, $session->getFocusedElement());
            $this->assertSame([], $session->getVisitedLinks());
            $this->assertNull($session->getTarget());
            $this->assertSame('black', $result->getComputedStyle($docs)['color']);
            $this->assertSame('yellow', $result->getComputedStyle($docs)['background-color']);
            $this->assertSame('#e5e5e5', $result->getComputedStyle($blog)['color']);
            $this->assertSame('the docs', self::textOnBackground($cells, [255, 255, 0]));
            $this->assertStringContainsString('the docs', $paint);
            $this->assertStringContainsString('the blog', $paint);
            $this->assertContains('#ffff00', array_column(array_filter($operations, static fn (array $op) => 'rectangle' === $op['type']), 'color'));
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
