<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class TerminalImageMapObjectFitTest extends TestCase
{
    public function testMapLinksFollowDocumentHitsWithoutChangingPaintedPixels()
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/ImageMapObjectFit.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (['contain', 'cover', 'none', 'fill'] as $fit) {
                foreach ([
                    '',
                    'padding:8px;border:4px solid;',
                    'padding:8px;border:4px solid;filter:brightness(1);',
                    'padding:8px;border:4px solid;opacity:.5;',
                    'padding:8px;border:4px solid;opacity:0;',
                    'padding:8px;border:4px solid;filter:opacity(0);',
                    'padding:8px;border:4px solid;mask-image:linear-gradient(transparent,transparent);',
                    'padding:8px;border:4px solid;clip-path:inset(50%);',
                    'padding:8px;border:4px solid;transform:translate(8px,16px);',
                ] as $edges) {
                    $metrics = new TerminalTextMeasurer();
                    $session = new HtmlRenderer()->createSession($html, new RenderingContext(192, 192, $metrics));
                    $document = $session->getDocument();
                    $image = $document->querySelector('img');
                    $image->setAttribute('style', 'box-sizing:content-box;width:128px;height:128px;object-fit:'.$fit.';'.$edges);
                    $source = $document->saveHtml();
                    $result = $session->render();
                    $renderer = new DisplayListRenderer($metrics, new MediaContext()->withDensity($density)->withForcedColors(false));
                    $lines = $renderer->render($result->getDisplayList(), 24, 12);
                    $links = self::links($lines);
                    foreach ($links as $row => $cells) {
                        foreach ($cells as $column => $href) {
                            $hit = $result->getElementAt(($column + .5) * 8, ($row + .5) * 16);
                            $this->assertSame('area' === $hit?->localName ? $hit->getAttribute('href') : null, $href, $density->value.' '.$fit.' '.$edges.' '.$row.','.$column);
                        }
                    }
                    $this->assertSame($source, $document->saveHtml());
                    $image->removeAttribute('usemap');
                    $withoutMap = $renderer->render($session->render()->getDisplayList(), 24, 12);
                    $this->assertSame(self::withoutLinks($withoutMap), self::withoutLinks($lines));
                }
            }
        }
    }

    public function testUnpaintedAnnotationsSurviveIdentityFilterAndExplicitClears()
    {
        $data = '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="16"><rect width="8" height="16" fill="green"/></svg>';
        $image = ['type' => 'svg', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'data' => $data, 'mime-type' => 'image/svg+xml', 'color' => '#000000'];
        $annotation = ['type' => 'image-map', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'regions' => [['shape' => 'rect', 'coords' => [0.0, 0.0, 16.0, 16.0], 'href' => 'https://example.com/a']]];
        foreach ([false, true] as $filtered) {
            $operations = [$image, $annotation];
            if ($filtered) {
                $operations = [['type' => 'push-filter', 'functions' => [['brightness', 1.0]]], ...$operations, ['type' => 'pop-filter']];
            }
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
            $this->assertSame([['https://example.com/a', 'https://example.com/a']], self::links($renderer->render(new DisplayList($operations), 2, 1)));
            $operations[] = array_replace($annotation, ['regions' => []]);
            $this->assertSame([[null, null]], self::links($renderer->render(new DisplayList($operations), 2, 1)));
        }
    }

    public function testMapAnnotationsSurviveRasterMasksAndOpacityWithoutSourceInk()
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/ImageMapObjectFit.html');
        $png = imagecreatetruecolor(8, 16);
        imagealphablending($png, false);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
        ob_start();
        imagepng($png);
        $mask = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        foreach ([false, true] as $forced) {
            foreach ([1, 0] as $opacity) {
                $session = new HtmlRenderer()->createSession($html, new RenderingContext(192, 192, new TerminalTextMeasurer()));
                $image = $session->getDocument()->querySelector('img');
                $image->setAttribute('style', 'width:128px;height:128px;padding:8px;border:4px solid;object-fit:contain;mask-image:url("'.$mask.'");opacity:'.$opacity);
                $result = $session->render();
                $this->assertContains('push-mask', array_column($result->getDisplayList()->getOperations(), 'type'));
                $this->assertSame('a', $result->getElementAt(20, 20)?->getAttribute('id'));
                $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors($forced));
                $lines = $renderer->render($result->getDisplayList(), 24, 12);
                $this->assertSame('https://example.com/a', self::links($lines)[1][2], 'Raster mask '.$opacity.' forced '.$forced);
                $image->removeAttribute('usemap');
                $withoutMap = $renderer->render($session->render()->getDisplayList(), 24, 12);
                $this->assertSame(self::withoutLinks($withoutMap), self::withoutLinks($lines));
            }
        }
    }

    public function testAnnotationsPreserveGlyphOwnershipAndAreRevokedByOverwrites()
    {
        $buffer = new CellBuffer(4, 1, true);
        $buffer->writeAnsiLines(['界A']);
        $before = iterator_to_array($buffer->getCoveredCells());
        $buffer->setHyperlink(0, 0, 'id=map;https://example.com/a');
        $buffer->setHyperlink(0, 1, 'id=other;https://example.com/b');
        $after = iterator_to_array($buffer->getCoveredCells());
        $withoutLink = static function (array $cell): array {
            unset($cell['link']);

            return $cell;
        };
        $this->assertSame(\array_map($withoutLink, $before), \array_map($withoutLink, $after));
        $empty = new CellBuffer(2, 1, true);
        $empty->setHyperlink(0, 0, 'id=map;https://example.com/a');
        $this->assertSame([], iterator_to_array($empty->getCoveredCells()));
        $this->assertSame([['https://example.com/a', 'https://example.com/a', null, null]], self::links($buffer->toLines()));
        $buffer->writeAnsiLines(['Z'], 0, 0);
        $this->assertSame([], iterator_to_array($buffer->getHyperlinkAnnotations()));
        $this->assertSame('Z A ', AnsiUtils::stripAnsiCodes($buffer->toLines()[0]));
    }

    public function testLaterPaintAndAncestorClipsKeepMapOwnershipScoped()
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/ImageMapObjectFit.html');
        foreach ([[8, 16], [16, 32]] as [$cellWidth, $cellHeight]) {
            foreach (['', 'filter:brightness(1);', 'transform-origin:0 0;transform:translate(8px,16px);'] as $effect) {
                $metrics = new TerminalTextMeasurer($cellWidth, $cellHeight);
                $session = new HtmlRenderer()->createSession('<div style="position:relative;width:112px;height:96px;overflow:hidden;'.$effect.'">'.$html.'<div id="overlay" style="position:absolute;left:16px;top:16px;width:16px;height:32px;background:red"></div></div><span id="after">After</span>', new RenderingContext(192, 192, $metrics));
                $document = $session->getDocument();
                $image = $document->querySelector('img');
                $image->setAttribute('style', 'width:128px;height:128px;padding:8px;border:4px solid;object-fit:contain');
                $result = $session->render();
                $renderer = new DisplayListRenderer($metrics, new MediaContext()->withForcedColors(false));
                $lines = $renderer->render($result->getDisplayList(), 24, 12);
                foreach (self::links($lines) as $row => $cells) {
                    foreach ($cells as $column => $href) {
                        $hit = $result->getElementAt(($column + .5) * $cellWidth, ($row + .5) * $cellHeight);
                        $this->assertSame('area' === $hit?->localName ? $hit->getAttribute('href') : null, $href, $effect.' '.$cellWidth.' '.$row.','.$column);
                    }
                }
                $this->assertNotEmpty($result->getBounds($document->getElementById('after')));
            }
        }
    }

    public function testSkippedNestedMasksRestoreAnnotationAndPaintState()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
        $mask = ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'source' => null, 'pattern' => ['x' => ['size' => 1.0], 'y' => ['size' => 1.0]], 'clip' => ['width' => 32.0, 'height' => 32.0], 'mode' => 'alpha'];
        $annotation = ['type' => 'image-map', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'regions' => [['shape' => 'default', 'coords' => [], 'href' => 'https://example.com/a']]];
        $operations = [
            $mask,
            ['type' => 'push-transform', 'matrix' => [1.0, 0.0, 0.0, 1.0, 8.0, 0.0]],
            ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0],
            $mask,
            ['type' => 'push-filter', 'functions' => [['brightness', 1.0]]],
            $annotation,
            ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'color' => '#ff0000'],
            ['type' => 'pop-filter'],
            ['type' => 'pop-mask'],
            ['type' => 'pop-clip'],
            ['type' => 'pop-transform'],
            ['type' => 'pop-mask'],
            [
                'type' => 'text',
                'x' => 24.0,
                'y' => 16.0,
                'width' => 8.0,
                'height' => 16.0,
                'font-size' => 16.0,
                'text' => 'Z',
                'color' => '#008000',
            ],
        ];
        $lines = $renderer->render(new DisplayList($operations), 4, 2);
        $this->assertSame([[null, 'https://example.com/a', null, null], [null, null, null, null]], self::links($lines));
        $this->assertSame(['    ', '   Z'], \array_map(AnsiUtils::stripAnsiCodes(...), $lines));
    }

    public function testLinkOnlyAnnotationsDoNotCreateShadowSourceCoverage()
    {
        $annotation = ['type' => 'image-map', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'regions' => [['shape' => 'default', 'coords' => [], 'href' => 'https://example.com/a']]];
        $operations = [['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'], $annotation, ['type' => 'pop-drop-shadow']];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
        $lines = $renderer->render(new DisplayList($operations), 2, 1);
        $this->assertSame([['https://example.com/a', null]], self::links($lines));
        $this->assertSame('  ', AnsiUtils::stripAnsiCodes($lines[0]));
        $this->assertStringNotContainsString('255;0;0', $lines[0]);
    }

    public function testAnnotationLinksUseTheExistingSafeHrefPolicyWithoutLeakingToTheNextFrame()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
        foreach (['https://example.com/a' => 'https://example.com/a', 'javascript:alert(1)' => null, "https://example.com/\x1b[31m" => null] as $href => $expected) {
            $annotation = ['type' => 'image-map', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'regions' => [['shape' => 'default', 'coords' => [], 'href' => $href]]];
            $this->assertSame([[$expected, null]], self::links($renderer->render(new DisplayList([$annotation]), 2, 1)));
            $this->assertSame(['  '], $renderer->render(new DisplayList([]), 2, 1));
        }
    }

    public function testTranslatedImageLeafCannotMoveItsOwnersAnnotation()
    {
        $document = \Dom\HTMLDocument::createFromString(file_get_contents(__DIR__.'/../Fixtures/ImageMapObjectFit.html'), \LIBXML_NOERROR);
        $image = $document->getElementById('image');
        $resource = ImageResource::fromString('<svg xmlns="http://www.w3.org/2000/svg" width="64" height="32"><rect width="64" height="32" fill="green"/></svg>');
        $leaf = new Fragment($image, new Rect(16, 8, 64, 32), [], null, [], $resource, [1.0, 0.0, 0.0, 1.0, 8.0, 16.0]);
        $owner = new Fragment($image, new Rect(0, 0, 80, 48), [], null, [$leaf]);
        $root = new Fragment($document->body, new Rect(0, 0, 96, 64), [], null, [$owner]);
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
        $links = self::links($renderer->render(new Painter()->paint($root), 12, 4));
        $this->assertSame([...array_fill(0, 4, 'https://example.com/a'), ...array_fill(0, 4, 'https://example.com/b'), ...array_fill(0, 4, null)], $links[0]);
        $this->assertSame([...array_fill(0, 4, 'https://example.com/a'), ...array_fill(0, 4, 'https://example.com/b'), ...array_fill(0, 4, null)], $links[1]);
        $this->assertSame(array_fill(0, 12, null), $links[3]);
    }

    public function testLeafMatrixRestorationKeepsDistinctAncestorClips()
    {
        $document = \Dom\HTMLDocument::createFromString(file_get_contents(__DIR__.'/../Fixtures/ImageMapObjectFit.html'), \LIBXML_NOERROR);
        $image = $document->getElementById('image');
        $resource = ImageResource::fromString('<svg xmlns="http://www.w3.org/2000/svg" width="64" height="32"><rect width="64" height="32" fill="green"/></svg>');
        foreach ([[1.0, 0.0, 0.0, 1.0, 8.0, 16.0], [0.0, 1.0, -1.0, 0.0, 72.0, -16.0]] as $leafMatrix) {
            $leaf = new Fragment($image, new Rect(32, 8, 64, 32), [], null, [], $resource, $leafMatrix);
            $owner = new Fragment($image, new Rect(16, 0, 80, 48), [], null, [$leaf], null, [1.0, 0.0, 0.0, 1.0, 16.0, 0.0]);
            $root = new Fragment($document->body, new Rect(0, 0, 80, 64), ['overflow' => 'hidden'], null, [$owner], null, [1.0, 0.0, 0.0, 1.0, 8.0, 16.0]);
            $display = new Painter()->paint($root);
            $result = new RenderingResult($document, new \SplObjectStorage(), $root, $display);
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
            foreach (self::links($renderer->render($display, 24, 8)) as $row => $cells) {
                foreach ($cells as $column => $href) {
                    $hit = $result->getElementAt(($column + .5) * 8, ($row + .5) * 16);
                    $this->assertSame('area' === $hit?->localName ? $hit->getAttribute('href') : null, $href, $row.','.$column.' '.json_encode($leafMatrix));
                }
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDenseAnnotationsFitTheExistingMillionCellBufferUnder128MiB()
    {
        $this->assertNotFalse(ini_set('memory_limit', '128M'));
        $annotation = ['type' => 'image-map', 'x' => 0.0, 'y' => 0.0, 'width' => 8000000.0, 'height' => 16.0, 'regions' => [['shape' => 'default', 'coords' => [], 'href' => 'https://example.com/a']]];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
        $lines = $renderer->render(new DisplayList([$annotation]), 1000000, 1);
        $this->assertSame(str_repeat(' ', 1000000), AnsiUtils::stripAnsiCodes($lines[0]));
        $this->assertSame(1, substr_count($lines[0], 'https://example.com/a'));
        $this->assertStringEndsWith("\x1b]8;;\x07", $lines[0]);
    }

    public function testDefaultAreasStayWithinFractionalAndEmptyOwnerBoxes()
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/ImageMapObjectFit.html');
        $html = str_replace('<area id="a" shape="rect" coords="0,0,32,32" href="https://example.com/a"><area id="b" shape="rect" coords="32,0,64,32" href="https://example.com/b">', '<area id="default" shape="default" href="https://example.com/default">', $html);
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([[8, 16], [16, 32]] as [$cellWidth, $cellHeight]) {
                foreach ([[7, 2], [3, 6], [7, 0], [0, 0], [4, 8], [12, 8], [-4, 8], [-3, 16]] as [$origin, $width]) {
                    $metrics = new TerminalTextMeasurer($cellWidth, $cellHeight);
                    $session = new HtmlRenderer()->createSession($html, new RenderingContext(4 * $cellWidth, 2 * $cellHeight, $metrics));
                    $image = $session->getDocument()->querySelector('img');
                    $image->setAttribute('style', 'margin-left:'.$origin.'px;width:'.$width.'px;height:16px;object-fit:fill');
                    $source = $session->getDocument()->saveHtml();
                    $result = $session->render();
                    $renderer = new DisplayListRenderer($metrics, new MediaContext()->withDensity($density)->withForcedColors(false));
                    foreach (self::links($renderer->render($result->getDisplayList(), 4, 2)) as $row => $cells) {
                        foreach ($cells as $column => $href) {
                            $hit = $result->getElementAt(($column + .5) * $cellWidth, ($row + .5) * $cellHeight);
                            $this->assertSame('area' === $hit?->localName ? $hit->getAttribute('href') : null, $href, $density->value.' '.$cellWidth.' '.$origin.' '.$width.' '.$row.','.$column);
                        }
                    }
                    $this->assertSame($source, $session->getDocument()->saveHtml());
                }
            }
        }
    }

    public function testAnnotationDomainDoesNotClearLinksOutsideItsOwnBox()
    {
        $text = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 16.0, 'font-size' => 16.0, 'text' => 'ABCD', 'color' => '#000000', 'href' => 'https://example.com/under'];
        foreach ([[7, 2, 16, false], [3, 6, 16, true], [4, 8, 16, true], [-4, 8, 16, false], [7, 0, 16, false], [7, -1, 16, false], [0, 32, 0, false], [0, 32, -1, false]] as [$origin, $width, $height, $first]) {
            $annotation = ['type' => 'image-map', 'x' => (float) $origin, 'y' => 0.0, 'width' => (float) $width, 'height' => (float) $height, 'regions' => [['shape' => 'default', 'coords' => [], 'href' => 'https://example.com/map']]];
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(false));
            $lines = $renderer->render(new DisplayList([$text, $annotation]), 4, 1);
            $this->assertSame([[$first ? 'https://example.com/map' : 'https://example.com/under', ...array_fill(0, 3, 'https://example.com/under')]], self::links($lines));
            $this->assertSame('ABCD', AnsiUtils::stripAnsiCodes($lines[0]));
        }
    }

    private static function withoutLinks(array $lines): array
    {
        return \array_map(static fn (string $line): string => preg_replace('/\\x1b\\]8;[^\\x07]*\\x07/', '', $line), $lines);
    }

    private static function links(array $lines): array
    {
        $result = [];
        foreach ($lines as $row => $line) {
            $href = null;
            $result[$row] = [];
            foreach (AnsiUtils::walkCells($line) as $cell) {
                if (preg_match('/^\x1b\]8;[^;]*;([^\x07]*)\x07$/', $cell['text'], $match)) {
                    $href = '' === $match[1] ? null : $match[1];
                } elseif ($cell['width'] > 0) {
                    for ($offset = 0; $offset < $cell['width']; ++$offset) {
                        $result[$row][$cell['col'] + $offset] = $href;
                    }
                }
            }
        }

        return $result;
    }
}
