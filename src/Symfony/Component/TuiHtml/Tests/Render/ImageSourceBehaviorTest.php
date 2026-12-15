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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class ImageSourceBehaviorTest extends TestCase
{
    public function testIdenticalImageHrefsStillActivateTheirDistinctSemanticOwners()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        $image = '<img src="data:image/svg+xml,'.rawurlencode($svg).'">';
        $view = (new HtmlBuilder())->build('<p style="margin:0"><a id="first" href="https://example.org">'.$image.'</a> gap <a id="second" href="https://example.org">'.$image.'</a></p>');
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(40, 20), null, null, $renderer);
        $view->mount($tui);
        try {
            $source = $view->getDocument()->saveHtml();
            $lines = implode("\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray());
            $this->assertGreaterThanOrEqual(2, substr_count($lines, "\x1b]8;;https://example.org\x07"));
            $events = [];
            $view->getSession()->on('link', static function ($event) use (&$events): void {
                $events[] = $event;
                $event->preventDefault();
            });
            foreach (['first', 'second'] as $id) {
                $anchor = $view->querySelector('#'.$id);
                $bounds = $view->getSession()->render()->getBounds($anchor->querySelector('img'))[0];
                $view->getSession()->handlePointerAt($bounds->x + 4, $bounds->y + 4, true);
                $this->assertSame($anchor, $events[array_key_last($events)]->target);
                $this->assertSame('https://example.org', $events[array_key_last($events)]->data['href']);
            }
            $this->assertCount(2, $events);
            $this->assertNotSame($events[0]->target, $events[1]->target);
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $second = $view->querySelector('#second');
            $second->setAttribute('href', 'https://example.org/changed');
            $view->getSession()->invalidate();
            $changed = implode("\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray());
            $this->assertStringContainsString("\x1b]8;;https://example.org/changed\x07", $changed);
            $this->assertSame($second, $view->querySelector('#second'));
        } finally {
            $view->unmount();
        }
    }

    public function testAuthorConstraintsRemainSourceFacts()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="red"/></svg>';
        foreach (['max-width:none;width:10ch' => 80.0, 'min-width:6ch' => 48.0, 'width:2ch!important;max-width:none' => 16.0] as $style => $width) {
            $view = (new HtmlBuilder())->build('<p style="width:3ch">Before <a href="/x"><img id="image" src="data:image/svg+xml,'.rawurlencode($svg).'" style="'.$style.'" alt="image"></a></p>');
            $image = $view->querySelector('#image');
            $result = $view->getSession()->render();
            $this->assertSame($width, $result->getBounds($image)[0]->width);
            $this->assertSame($style, $image->getAttribute('style'));
        }
        $view = (new HtmlBuilder())->build('<img id="image" src="data:image/svg+xml,'.rawurlencode($svg).'" style="height:2lh!important;width:2ch;max-width:none">');
        $image = $view->querySelector('#image');
        $result = $view->getSession()->render();
        $this->assertSame(32.0, $result->getBounds($image)[0]->height);
        $this->assertSame('2lh', $result->getComputedStyle($image)['height']);
    }

    public function testAriaLabelIsRetainedWithoutInventingVisibleAlternativeText()
    {
        $view = (new HtmlBuilder())->build('<p>Before <a href="/x"><svg aria-label="logo"></svg> After</a></p>');
        $svg = $view->querySelector('svg');
        $source = $view->getDocument()->saveHtml();
        $result = $view->getSession()->render();
        $texts = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text');
        $this->assertStringNotContainsString('logo', implode('', $texts));
        $this->assertStringContainsString('Before', implode('', $texts));
        $this->assertStringContainsString('After', implode('', $texts));
        $this->assertSame('logo', $svg->getAttribute('aria-label'));
        $this->assertSame($svg, $view->querySelector('svg'));
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $bounds = $result->getBounds($svg)[0];
        $this->assertSame([304.0, 160.0], [$bounds->width, $bounds->height]);
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(40, 20), null, null, $renderer);
        $view->mount($tui);
        try {
            $plain = AnsiUtils::stripAnsiCodes(implode("\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray()));
            $this->assertStringNotContainsString('logo', $plain);
            $this->assertStringContainsString('Before', $plain);
            $this->assertStringContainsString('After', $plain);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
        }
    }

    public function testWideImagesRemainAtomicAcrossTheOriginalWrappingModes()
    {
        $png = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        foreach (['', 'overflow-wrap:anywhere', 'overflow-wrap:break-word', 'word-break:break-all'] as $mode) {
            foreach ([3, 5, 8, 12] as $columns) {
                foreach ([['A ', ' Z'], ['界 ', ' 後'], ["e\u{0301} ", ' Z']] as [$before, $after]) {
                    $view = (new HtmlBuilder())->build('<p style="width:'.$columns.'ch;'.$mode.'">'.$before.'<a href="https://example.org"><img id="image" src="'.$png.'" width="64" height="16" alt="wide"></a>'.$after.'</p>');
                    $image = $view->querySelector('#image');
                    $source = $view->getDocument()->saveHtml();
                    $result = $view->getSession()->render();
                    $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
                    $this->assertCount(1, $images);
                    $this->assertSame([64.0, 16.0], [$images[0]['width'], $images[0]['height']]);
                    $this->assertSame('inline', $result->getComputedStyle($image)['display']);
                    $this->assertSame('none', $result->getComputedStyle($image)['max-width'] ?? 'none');
                    $this->assertSame($image, $view->querySelector('#image'));
                    $this->assertSame($source, $view->getDocument()->saveHtml());
                    $texts = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
                    $this->assertStringContainsString(trim($before), $texts);
                    $this->assertStringContainsString(trim($after), $texts);
                    $this->assertDoesNotMatchRegularExpression('/[\x{100000}-\x{10FFFF}]/u', $texts);
                }
            }
        }
    }

    public function testAnimatedDimensionsKeepOneImageAndTheSemanticSource()
    {
        $png = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        $view = (new HtmlBuilder())->build('<style>@keyframes size{from{width:8ch}to{width:4ch}}img{animation:size 1s linear infinite}</style><p style="width:5ch">A <a href="/x"><img src="'.$png.'" width="64" height="16" alt="wide"></a> Z</p>');
        $image = $view->querySelector('img');
        $source = $view->getDocument()->saveHtml();
        foreach ([64.0, 48.0] as $width) {
            $result = $view->getSession()->render();
            $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
            $this->assertCount(1, $images);
            $this->assertSame($width, $result->getBounds($image)[0]->width);
            $this->assertSame($width, $images[0]['width']);
            $this->assertSame($image, $view->querySelector('img'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $view->getSession()->advance(.5);
        }
    }

    public function testReplacingImageSourceChangesPixelsWithoutReplacingItsOwner()
    {
        $svg = static fn (string $color): string => 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="'.$color.'"/></svg>');
        $view = (new HtmlBuilder())->build('<p id="p">Before <a href="/x"><img id="image" src="'.$svg('red').'" alt="image"></a> After</p>');
        $owner = $view->querySelector('#p');
        $image = $view->querySelector('#image');
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(40, 20), null, null, $renderer);
        $view->mount($tui);
        try {
            $before = $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray();
            $image->setAttribute('src', $svg('#00ff00'));
            $view->getSession()->invalidate();
            $after = $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray();
            $this->assertNotSame($before, $after);
            $this->assertStringContainsString('38;2;0;255;0', implode("\n", $after));
            $this->assertSame($owner, $view->querySelector('#p'));
            $this->assertSame($image, $view->querySelector('#image'));
            $this->assertSame($after, $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray());
        } finally {
            $view->unmount();
        }
    }

    public function testSeveralVectorsRetainTheirInheritedCssColorsAndAssets()
    {
        $svg = '<svg viewBox="0 0 24 24"><rect width="24" height="24" fill="currentColor"/></svg>';
        $view = (new HtmlBuilder())->build('<p><a href="/x" style="color:#00ff00">A '.$svg.' '.$svg.'</a> <span style="color:#ff0000">B '.$svg.'</span> C</p>');
        $source = $view->getDocument()->saveHtml();
        $result = $view->getSession()->render();
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertCount(3, $operations);
        $this->assertSame(['#00ff00', '#00ff00', '#ff0000'], array_column($operations, 'color'));
        foreach ($operations as $op) {
            $this->assertStringContainsString('viewBox="0 0 24 24"', $op['data']);
        }
        $this->assertSame($source, $view->getDocument()->saveHtml());
        foreach ($view->getDocument()->querySelectorAll('svg') as $index => $element) {
            $this->assertSame($operations[$index]['color'], $result->getComputedStyle($element)['color']);
        }
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(40, 20), null, null, $renderer);
        $view->mount($tui);
        try {
            $lines = implode("\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray());
            $this->assertStringContainsString('38;2;0;255;0', $lines);
            $this->assertStringContainsString('38;2;255;0;0', $lines);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
        }
    }

    public function testProgrammaticDomInsertionKeepsTheDocumentWrapperAndImageLink()
    {
        $png = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        $view = (new HtmlBuilder())->build('<p id="p">Before</p>');
        $owner = $view->querySelector('#p');
        $wrapper = $view->getRoot();
        $view->getSession()->render();
        $owner->innerHTML = 'Before <a href="https://example.org"><img src="'.$png.'" alt="image"></a> After';
        $view->getSession()->invalidate();
        $result = $view->getSession()->render();
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame('https://example.org', $images[0]['href']);
        $this->assertSame($owner, $view->querySelector('#p'));
        $this->assertSame($wrapper, $view->getRoot());
        $this->assertSame('image', $owner->querySelector('img')->getAttribute('alt'));
    }

    public function testActualSquareRasterKeepsItsRawRatioAfterRepeatedCssResizing()
    {
        $image = imagescale(imagecreatefrompng(__DIR__.'/../Fixtures/Compat/quadrants.png'), 8, 8);
        ob_start();
        imagepng($image);
        $src = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $view = (new HtmlBuilder())->build('<img id="image" src="'.$src.'">');
        $owner = $view->querySelector('#image');
        foreach ([null, 'width:32px', null] as $index => $style) {
            if (null === $style) {
                $owner->removeAttribute('style');
            } else {
                $owner->setAttribute('style', $style);
            }
            $view->getSession()->invalidate();
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($owner)[0];
            $this->assertSame([[8.0, 16.0], [32.0, 32.0], [8.0, 16.0]][$index], [$bounds->width, $bounds->height]);
            $this->assertSame($src, $owner->getAttribute('src'));
            $this->assertSame($owner, $view->querySelector('#image'));
        }
    }

    public function testTransparentAndRtlImagesKeepTheirCompleteAtomicSource()
    {
        $image = imagecreatetruecolor(16, 16);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 0x7F000000);
        imagefilledrectangle($image, 0, 0, 5, 15, 0xFF0000);
        imagefilledrectangle($image, 10, 0, 15, 15, 0x00FF00);
        ob_start();
        imagepng($image);
        $transparent = ob_get_clean();
        $png = file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png');
        foreach ([['ltr', $transparent], ['rtl', $png]] as [$direction, $data]) {
            $view = (new HtmlBuilder())->build('<p style="width:5ch;direction:'.$direction.'">A <a href="/x"><img src="data:image/png;base64,'.base64_encode($data).'" width="64" height="16" alt="image"></a> Z</p>');
            $owner = $view->querySelector('img');
            $source = $view->getDocument()->saveHtml();
            $result = $view->getSession()->render();
            $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
            $this->assertCount(1, $images);
            $this->assertSame($data, $images[0]['data']);
            $this->assertSame([64.0, 16.0], [$images[0]['width'], $images[0]['height']]);
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $this->assertSame($owner, $view->querySelector('img'));
        }
    }

    public function testOriginalAuthoredModesKeepOneAtomicAsset()
    {
        $png = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        foreach (['width:8ch', 'height:2lh', 'max-width:4ch', 'max-width:none', 'max-width:100%!important', 'min-width:10ch', 'width:auto;height:auto', 'display:inline-block', 'white-space:nowrap', 'overflow-wrap:normal', 'border:1px solid red', 'padding:1ch', 'opacity:.5'] as $style) {
            $view = (new HtmlBuilder())->build('<p style="width:5ch">A <a href="/x"><img src="'.$png.'" width="64" height="16" style="'.$style.'" alt="wide"></a> Z</p>');
            $image = $view->querySelector('img');
            $result = $view->getSession()->render();
            $this->assertCount(1, array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
            $this->assertSame($style, $image->getAttribute('style'));
            $this->assertSame($image, $view->querySelector('img'));
        }
    }

    public function testOriginalHoverDeclarationChangesComputedFactsWithoutSplittingTheAsset()
    {
        $png = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        $view = (new HtmlBuilder())->build('<style>#box:hover img{max-width:100%}</style><div id="box"><p style="width:5ch">A <a href="/x"><img src="'.$png.'" width="64" height="16" alt="image"></a> Z</p></div>');
        $owner = $view->querySelector('#box');
        $image = $view->querySelector('img');
        $source = $view->getDocument()->saveHtml();
        foreach ([false, true, false] as $hovered) {
            $bounds = $view->getSession()->render()->getBounds($image)[0];
            $view->getSession()->handlePointerAt($hovered ? $bounds->x + 4 : -1, $hovered ? $bounds->y + 4 : -1);
            $result = $view->getSession()->render();
            $this->assertSame($hovered ? '100%' : 'none', $result->getComputedStyle($image)['max-width'] ?? 'none');
            $this->assertCount(1, array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
            $this->assertSame($image, $view->querySelector('img'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    public function testImplicitVectorInkUsesTheTerminalCanvasTextProfile()
    {
        $svg = '<svg viewBox="0 0 24 24"><rect width="24" height="24" fill="currentColor"/></svg>';
        foreach ([[ColorScheme::Light, [], '#e5e5e5', '38;2;229;229;229'], [ColorScheme::Dark, [], '#e5e5e5', '38;2;229;229;229'], [ColorScheme::Light, ['canvastext' => 'light-dark(#000000,#ffffff)'], '#000000', '38;2;0;0;0'], [ColorScheme::Dark, ['canvastext' => 'light-dark(#000000,#ffffff)'], '#ffffff', '38;2;255;255;255']] as [$scheme, $colors, $color, $sgr]) {
            $view = (new HtmlBuilder())->build('<p>Before <a href="/x">'.$svg.' After</a></p>');
            if ($colors) {
                $context = $view->getSession()->getContext();
                $view->getSession()->setContext(
                    new \Symfony\Component\HtmlRenderer\RenderingContext(
                        $context->width,
                        $context->height,
                        $context->textMeasurer,
                        $context->resourceLoader,
                        $context->layoutMetrics,
                        $context->defaultFont,
                        $context->mediaFeatures,
                        $context->userAgentStylesheet,
                        $colors,
                        $context->hyphenator,
                        $context->replacedContentResolver,
                        $context->colorLookup,
                        $context->allowUnitlessLengths,
                        $context->stableMeasurements,
                    ),
                );
            }
            $source = $view->getDocument()->saveHtml();
            $owner = $view->querySelector('svg');
            $renderer = new Renderer();
            $tui = new Tui(null, new VirtualTerminal(40, 20), null, null, $renderer);
            $view->mount($tui);
            try {
                $view->getRoot()->setMediaContext(new MediaContext($scheme, Density::Regular, false, false));
                $lines = implode("\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 20))->toArray());
                $result = $view->getSession()->render();
                $this->assertSame($color, $result->getComputedStyle($owner)['color']);
                $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
                $this->assertCount(1, $images);
                $this->assertSame($color, $images[0]['color']);
                $this->assertStringContainsString($sgr, $lines);
                $this->assertSame($source, $view->getDocument()->saveHtml());
                $this->assertSame($owner, $view->querySelector('svg'));
            } finally {
                $view->unmount();
            }
        }
    }
}
