<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class TerminalTableStylesheetTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testBothProfilesKeepTheTerminalTableSpacingPolicy(bool $documentSpacing, Density $density)
    {
        $html = '<table><tr><td colspan="2">Supercalifragil</td><td>z</td></tr><tr><td>x</td><td>a b c d e f g h i j</td><td>a b c d e f g h i j k l m n o p</td></tr></table>';
        $builder = $documentSpacing ? new HtmlBuilder() : HtmlBuilderFactory::withoutDocumentSpacing();
        $view = $builder->build('<style>td { padding: 0 } tr { gap: 1ch }</style>'.$html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $cells = $view->querySelectorAll('td');
        $lines = $view->getRoot()->render(new RenderContext(20, 20));
        $this->assertSame('Supercalifragil  z', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
        $result = $view->getSession()->render();
        $this->assertGreaterThanOrEqual(120.0, $result->getBounds($cells[0])[0]->width);
        $this->assertSame(136.0, $result->getBounds($cells[1])[0]->x);
        $this->assertSame($cells[0], $view->querySelector('td'));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideTableSources')]
    public function testNativeTableSourcesKeepTheirSpacing(string $html, array $expected, bool $documentSpacing, Density $density)
    {
        $builder = $documentSpacing ? new HtmlBuilder() : HtmlBuilderFactory::withoutDocumentSpacing();
        $view = $builder->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $lines = $view->getRoot()->render(new RenderContext(20, 20));
        $this->assertSame($expected, \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), iterator_to_array($lines)));
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideTableSources(): iterable
    {
        $sources = [
            'group' => ['<style>td { padding: 0 } caption { text-align: left }</style><table><thead><tr><td rowspan="2">A</td><td>h</td></tr></thead><tbody><tr><td>b1</td><td>b2</td></tr></tbody></table>', ['A  h', 'b1 b2']],
            'rowspan0' => ['<style>td { padding: 0 } tr { gap: 1ch }</style><table><tbody><tr><td rowspan="0">A</td><td>1</td></tr><tr><td>2</td></tr></tbody><tbody><tr><td>x</td><td>3</td></tr></tbody></table>', ['A 1', '  2', 'x 3']],
            'minword' => ['<style>table { width: 5ch } td { padding: 0 } tr { gap: 1ch }</style><table><tr><td>aaaa</td><td>bbbbbbb cc</td></tr></table>', ['aaaa bbbbbbb', '     cc']],
            'simple-custom' => ['<style>table{--tui-cell-spacing:2ch}td{padding:0}</style><table><tr><td>A</td><td>B</td></tr></table>', ['A  B']],
            'simple-zero' => ['<style>table{border-spacing:0}td{padding:0}</style><table><tr><td>A</td><td>B</td></tr></table>', ['AB']],
        ];
        foreach ($sources as $name => [$html, $expected]) {
            foreach (self::provideProfiles() as $profile => [$documentSpacing, $density]) {
                yield $name.' '.$profile => [$html, $expected, $documentSpacing, $density];
            }
        }
    }

    public static function provideProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' document spacing' => [true, $density];
            yield $density->value.' no document spacing' => [false, $density];
        }
    }
}
