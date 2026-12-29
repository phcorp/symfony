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

final class RetainedReadingFlowScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalActionEndsAtTheExpectedSourceAndPaintedFocus(string $variant, array $options, string $expectedId, Density $density)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-reading-flow.html');
        $variants = [];
        foreach (FixtureVariants::fromHtml($html) as [$name, $original]) {
            $variants[$name] = $original;
        }
        $this->assertSame($options, $variants[$variant]);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $expected = $document->getElementById($expectedId);
        $this->assertSame($expected, $session->getFocusedElement());
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($expected)['color']);
        $this->assertNotEmpty($result->getBounds($expected));
        $paint = implode("\r\n", $lines);
        $this->assertStringContainsString($expected->textContent, AnsiUtils::stripAnsiCodes($paint));
        $cells = TerminalCellSnapshot::normalize($paint, 60, 80);
        $bounds = $result->getBounds($expected)[0];
        $redText = false;
        foreach ($cells as $row => $columns) {
            foreach ($columns as $column => $cell) {
                if ($column * 8 >= $bounds->x && $column * 8 < $bounds->x + $bounds->width && $row * 16 >= $bounds->y && $row * 16 < $bounds->y + $bounds->height && preg_match('/[A-Za-z0-9]/', $cell[0]) && [255, 0, 0] === $cell[1]) {
                    $redText = true;
                }
            }
        }
        $this->assertTrue($redText);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $session->getDocument());
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['next' => [['keys' => 'f6,f6'], 'g1'], 'then' => [['keys' => 'f6,f6,f6'], 'g3'], 'visual' => [['focus' => '#r3', 'keys' => 'f6'], 'r2'], 'flow' => [['focus' => '#f2', 'keys' => 'f6'], 'f3'], 'ordered' => [['focus' => '#o3', 'keys' => 'f6'], 'o1']] as $variant => [$options, $expectedId]) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                yield $variant.' '.$density->value => [$variant, $options, $expectedId, $density];
            }
        }
    }
}
