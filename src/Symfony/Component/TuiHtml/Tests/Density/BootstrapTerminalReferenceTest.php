<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Density;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class BootstrapTerminalReferenceTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testPinnedBootstrapHasReviewedTerminalCells(string $id, int $columns, int $rows, Density $density)
    {
        $actual = self::capture($columns, $rows, $density);
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/BootstrapTerminal/'.$id.'.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame($reference['source'], $actual['source']);
        $this->assertSame([8.0, 16.0], $actual['cellSize']);
        $this->assertSame([$columns * 8.0, $rows * 16.0], $actual['viewport']);
        $this->assertTrue($actual['sourceUnchanged']);
        $this->assertTrue($actual['identityRetained']);
        $this->assertSame(TerminalTextMeasurer::class, $actual['provider']);
        $this->assertSame($density->value, $actual['density']);
        $this->assertSame('light', $actual['scheme']);
        $this->assertSame('none', $actual['forcedColors']);
        $this->assertSame([16.0, 16.0, $columns * 8.0 - 32.0], \array_slice($actual['bounds']['container'][0], 0, 3));
        foreach (['column-a', 'column-b'] as $column) {
            $this->assertSame(32.0, $actual['bounds'][$column][0][0]);
            $this->assertSame($columns * 8.0 - 64.0, $actual['bounds'][$column][0][2]);
        }
        $this->assertGreaterThanOrEqual($actual['bounds']['column-a'][0][1] + $actual['bounds']['column-a'][0][3], $actual['bounds']['column-b'][0][1]);
        $this->assertLessThan($actual['bounds']['table'][0][1], $actual['bounds']['button'][0][1]);
        $swatch = $actual['bounds']['bootstrap-swatch'][0];
        $this->assertSame([40.0, 32.0], \array_slice($swatch, 2));
        $this->assertSame([32, 64, 192], self::cellAt($actual['cells'], (int) (($swatch[0] + 20) / 8), (int) (($swatch[1] + 16) / 16))[2]);
        $this->assertSame([255, 255, 255], self::cellAt($actual['cells'], $columns - 1, $rows - 1)[2]);
        $text = implode(' ', $actual['textRows']);
        foreach (['Overview', 'Details', 'Static card', 'Name', 'Ada', 'Continue', 'Item', 'Count', 'Cards'] as $literal) {
            $this->assertStringContainsString($literal, $text);
        }
        $this->assertSame($reference['cells'], $actual['cells']);
        $this->assertSame($reference['textRows'], $actual['textRows']);
    }

    public static function provideProfiles(): iterable
    {
        foreach (['narrow' => [48, 53], 'tablet' => [96, 64], 'wide' => [180, 57]] as $name => [$columns, $rows]) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                yield $name.'-'.$density->value => [$name.'-'.$density->value, $columns, $rows, $density];
            }
        }
    }

    private static function capture(int $columns, int $rows, Density $density): array
    {
        $fixture = \dirname(new \ReflectionClass(HtmlRenderer::class)->getFileName()).'/Tests/Fixtures/BrowserReference';
        $template = file_get_contents($fixture.'/bootstrap-static.html');
        $css = file_get_contents($fixture.'/bootstrap/bootstrap.css');
        $license = file_get_contents($fixture.'/bootstrap/LICENSE');
        self::assertSame('4df5807d5807353e17dda52a7ee6c0acb9aabb1401553b026136a2b3e145b480', hash('sha256', $css));
        self::assertSame('bc0cd18d94c028f1c0b62ec9fdaddcb9921c1e07c29cf52dc7df8cca9daf2488', hash('sha256', $license));
        $html = str_replace('/* BOOTSTRAP_CSS */', $css, $template);
        $metrics = new TerminalTextMeasurer(8, 16);
        $context = new RenderingContext($columns * 8, $rows * 16, $metrics, null, null, null, [], null, ['default' => '#e5e5e5']);
        $session = new HtmlRenderer()->createSession($html, $context);
        $document = $session->getDocument();
        $before = $document->saveHtml();
        $name = $document->getElementById('name');
        $widget = new DocumentWidget($session, $metrics);
        $widget->setMediaContext(new MediaContext(ColorScheme::Light, $density, false, false, true, new CellSize(8, 16), false, MediaContext::TRUE_COLORS));
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $tui->add($widget);
        try {
            $tui->start();
            $tui->setFocus(null);
            $tui->processRender();
            $result = $session->render();
            $output = $terminal->getOutput();
            $bounds = $styles = [];
            foreach ($document->querySelectorAll('[data-reference]') as $element) {
                $bounds[$element->id] = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
                $styles[$element->id] = array_intersect_key($result->getComputedStyle($element), array_flip(['color', 'background-color', 'font-size', 'line-height', 'display']));
            }
            $used = $session->getContext();
            $proof = [
                'sourceUnchanged' => $before === $document->saveHtml(),
                'identityRetained' => $document === $session->getDocument() && $name === $document->getElementById('name'),
                'provider' => $used->textMeasurer::class,
                'cellSize' => [$used->textMeasurer->cellWidth, $used->textMeasurer->cellHeight],
                'viewport' => [$used->width, $used->height],
                'density' => $used->mediaFeatures['tui-density']['value'],
                'scheme' => $used->mediaFeatures['prefers-color-scheme'],
                'forcedColors' => $used->mediaFeatures['forced-colors'],
            ];
        } finally {
            $tui->remove($widget);
            $tui->stop();
        }
        $screen = new ScreenBuffer($columns, $rows);
        $screen->write($output);
        $snapshot = str_replace("\x1b[", '⟨', $screen->getStyledScreen())."\n";
        $cells = TerminalCellSnapshot::normalize($snapshot, $columns, $rows, [229, 229, 229], [0, 0, 0]);
        $runs = [];
        foreach ($cells as $row => $line) {
            foreach ($line as $column => $cell) {
                $last = \count($runs[$row] ?? []) - 1;
                if ($last >= 0 && $runs[$row][$last][0] + $runs[$row][$last][1] === $column && $runs[$row][$last][2] === $cell) {
                    ++$runs[$row][$last][1];
                } else {
                    $runs[$row][] = [$column, 1, $cell];
                }
            }
        }

        return ['source' => ['bootstrap' => '6.0.0-alpha.2', 'templateSha256' => hash('sha256', $template), 'cssSha256' => hash('sha256', $css), 'licenseSha256' => hash('sha256', $license), 'documentSha256' => hash('sha256', $html)], ...$proof, 'cells' => $runs, 'textRows' => explode("\n", $screen->getScreen()), 'bounds' => $bounds, 'styles' => $styles];
    }

    private static function cellAt(array $rows, int $column, int $row): array
    {
        foreach ($rows[$row] ?? [] as [$start, $count, $cell]) {
            if ($column >= $start && $column < $start + $count) {
                return $cell;
            }
        }
        self::fail('The reviewed paint witness has no terminal cell.');
    }
}
