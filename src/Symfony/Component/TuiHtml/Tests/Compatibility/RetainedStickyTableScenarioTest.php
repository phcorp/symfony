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

final class RetainedStickyTableScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalTableScrollKeepsTheHeaderVisible(string $variant, Density $density, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-sticky-table.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $port = $document->querySelector('cells' === $variant ? '.cells' : '.groups');
        $heading = $port->querySelector('thead');
        $cells = iterator_to_array($port->querySelectorAll('th'));
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($heading, $port->querySelector('thead'));
        $result = $session->render();
        $scroll = $result->getScrollGeometry($port);
        $this->assertNotNull($scroll);
        $this->assertSame(64., $scroll->offsetY);
        $this->assertSame(64., $scroll->maxY);
        foreach ('cells' === $variant ? $cells : [$heading] as $sticky) {
            $this->assertSame('sticky', $result->getComputedStyle($sticky)['position']);
            $this->assertSame($scroll->port->y, $result->getBounds($sticky)[0]->y);
        }
        $physical = \array_map(AnsiUtils::stripAnsiCodes(...), $lines);
        $headerRow = $physical[(int) ($scroll->port->y / 16)];
        $this->assertStringContainsString('cells' === $variant ? 'Sticky cells' : 'Sticky head', $headerRow);
        $this->assertStringContainsString('Size', $headerRow);
        $this->assertStringContainsString('g', implode("\n", \array_slice($physical, (int) ($scroll->port->y / 16), (int) ($scroll->port->height / 16))));
    }

    public static function provideOriginalActions(): iterable
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-sticky-table.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                if (isset($options['scroll'])) {
                    yield $density->value.' '.$variant => [$variant, $density, $options];
                }
            }
        }
    }
}
