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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class RetainedColorSemanticsTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testColorFunctionsReachComputedStylesAndActualTerminalCells(Density $density, ColorScheme $scheme)
    {
        $view = new HtmlBuilder()->build('<!DOCTYPE html><p id="p" style="color:color-mix(in srgb, red 50%, blue)">Text</p>');
        // color-mix() computes to color(srgb), like Chrome's
        $this->paint($view, $density, $scheme, 'color(srgb 0.5 0 0.5)', null, [128, 0, 128], [0, 0, 0], '');
    }

    #[DataProvider('colors')]
    public function testComputedColorsAndTerminalAdaptationPreserveSourceDeclarations(Density $density, ColorScheme $scheme, string $declarations, string $color, ?string $background, array $foreground, array $paintedBackground, string $attributes)
    {
        $view = new HtmlBuilder()->build('<!DOCTYPE html><section style="color:green;background:white"><p id="p" style="'.$declarations.'">Text</p></section>');
        $this->assertSame($declarations, $view->getById('p')->getAttribute('style'));
        $this->paint($view, $density, $scheme, $color, $background, $foreground, $paintedBackground, $attributes);
    }

    public static function profiles(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (ColorScheme::cases() as $scheme) {
                yield $density->value.' '.$scheme->value => [$density, $scheme];
            }
        }
    }

    public static function colors(): iterable
    {
        foreach (self::profiles() as $profile => [$density, $scheme]) {
            $dark = ColorScheme::Dark === $scheme;
            $branch = $dark ? '#0000ff' : '#ff0000';
            $ink = $dark ? [0, 0, 255] : [255, 0, 0];
            foreach ([
                'color:red;background:blue' => ['red', 'blue', [255, 0, 0], [0, 0, 255], ''],
                'color:208;background:bright-red' => ['#ff8700', '#ff0000', [255, 135, 0], [255, 0, 0], ''],
                'opacity:.5;color:light-dark(red,blue)' => [$branch, null, $ink, [255, 255, 255], '2'],
                '--x:default;color:var(--x)' => ['#e5e5e5', null, [229, 229, 229], [255, 255, 255], ''],
                'accent-color:orange;color:AccentColorText;background:AccentColor' => [$dark ? '#000000' : '#ffffff', $dark ? '#99c8ff' : '#0075ff', $dark ? [0, 0, 0] : [255, 255, 255], $dark ? [153, 200, 255] : [0, 117, 255], ''],
                'color:color-mix(in srgb,currentColor 50%,blue)' => ['color(srgb 0 0.25098039215686274 0.5)', null, [0, 64, 128], [255, 255, 255], ''],
                'background-color:color-mix(in srgb,currentColor 50%,blue)' => ['green', 'color(srgb 0 0.25098039215686274 0.5)', [0, 128, 0], [0, 64, 128], ''],
                'color:light-dark(red,blue)' => [$branch, null, $ink, [255, 255, 255], ''],
                'color:currentColor;background:currentColor' => ['green', 'green', [0, 128, 0], [0, 128, 0], ''],
                'color:rgba(255,0,0,.5);background:rgba(0,0,255,.5)' => ['rgba(255, 0, 0, 0.5)', 'rgba(0, 0, 255, 0.5)', [192, 64, 128], [128, 128, 255], ''],
                'color:red;all:initial' => ['#e5e5e5', null, [229, 229, 229], [255, 255, 255], ''],
                'background:red;background:none' => ['green', 'transparent', [0, 128, 0], [255, 255, 255], ''],
                'background:blue;background:0 0' => ['green', 'transparent', [0, 128, 0], [255, 255, 255], ''],
                'background:blue;background:linear-gradient(red,blue) red;background-color:green' => ['green', 'green', [0, 128, 0], [128, 0, 128], ''],
            ] as $declarations => [$color, $background, $foreground, $paintedBackground, $attributes]) {
                yield $profile.' '.$declarations => [$density, $scheme, $declarations, $color, $background, $foreground, $paintedBackground, $attributes];
            }
        }
    }

    private function paint(\Symfony\Component\TuiHtml\Html\HtmlView $view, Density $density, ColorScheme $scheme, string $color, ?string $background, array $foreground, array $paintedBackground, string $attributes): void
    {
        $document = $view->getDocument();
        $paragraph = $view->getById('p');
        $source = $document->saveHtml();
        $view->getRoot()->setMediaContext(new MediaContext($scheme, $density));
        $terminal = new VirtualTerminal(60, 16);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            $style = $result->getComputedStyle($paragraph);
            $this->assertSame($color, $style['color']);
            $this->assertSame($background, $style['background-color'] ?? null);
            $this->assertSame($paragraph, $document->getElementById('p'));
            $this->assertSame($source, $document->saveHtml());
            $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'Text' === $operation['text']));
            $this->assertCount(1, $texts);
            $this->assertSame(['red' => '#ff0000', 'green' => '#008000', 'color(srgb 0.5 0 0.5)' => '#800080', 'color(srgb 0 0.25098039215686274 0.5)' => '#004080'][$color] ?? $color, $texts[0]['color']);
            $found = [];
            foreach (TerminalCellSnapshot::normalize($terminal->consumeOutput(), 60, 16, [229, 229, 229]) as $row) {
                foreach ($row as $cell) {
                    if (\in_array($cell[0], ['T', 'e', 'x', 't'], true)) {
                        $found[] = $cell;
                    }
                }
            }
            $this->assertSame(\array_map(static fn (string $character): array => [$character, $foreground, $paintedBackground, $attributes], str_split('Text')), $found);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
