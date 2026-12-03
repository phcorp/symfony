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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class TerminalUsedColorSchemeTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testTerminalPolicyOptsIntoItsSchemeWhileAuthoredNormalUsesTheLightBranch(Density $density, ColorScheme $scheme)
    {
        $html = '<p id="default" style="color:light-dark(red,blue)">Default</p><p id="normal" style="color-scheme:normal;color:light-dark(red,blue)">Normal</p>';
        $this->check($density, $scheme, new HtmlBuilder(), $html, 'dark' === $scheme->value ? '#0000ff' : '#ff0000', $scheme->value);
    }

    #[DataProvider('densities')]
    public function testACallerUaProfileRemainsAboveTheTerminalSchemeDefault(Density $density)
    {
        $builder = new HtmlBuilder(new RenderingContext(320, 160, null, null, null, null, [], 'html{color-scheme:light}p{margin:0}'));
        $this->check($density, ColorScheme::Dark, $builder, '<p id="default" style="color:light-dark(red,blue)">Default</p><p id="normal" style="color-scheme:normal;color:light-dark(red,blue)">Normal</p>', '#ff0000', 'light');
    }

    #[DataProvider('densities')]
    public function testACustomUaWithoutSchemeOptInRemainsACompleteReplacement(Density $density)
    {
        $builder = new HtmlBuilder(new RenderingContext(320, 160, null, null, null, null, [], 'p{margin:0}'));
        $this->check($density, ColorScheme::Dark, $builder, '<p id="default" style="color:light-dark(red,blue)">Default</p><p id="normal" style="color-scheme:normal;color:light-dark(red,blue)">Normal</p>', '#ff0000', 'normal');
    }

    #[DataProvider('profiles')]
    public function testCallerMediaPreferenceSelectsTheManagedTerminalScheme(Density $density, ColorScheme $native)
    {
        $preference = ColorScheme::Dark === $native ? 'light' : 'dark';
        $builder = new HtmlBuilder(new RenderingContext(320, 160, null, null, null, null, ['prefers-color-scheme' => $preference]));
        $this->check($density, $native, $builder, '<p id="default" style="color:light-dark(red,blue)">Default</p><p id="normal" style="color-scheme:normal;color:light-dark(red,blue)">Normal</p>', 'dark' === $preference ? '#0000ff' : '#ff0000', $preference);
    }

    #[DataProvider('densities')]
    public function testTheDocumentMetaHintOverridesTheTerminalUaDefault(Density $density)
    {
        $this->check($density, ColorScheme::Light, new HtmlBuilder(), '<meta name="color-scheme" content="dark"><p id="default" style="color:light-dark(red,blue)">Default</p><p id="normal" style="color-scheme:normal;color:light-dark(red,blue)">Normal</p>', '#0000ff', 'dark');
    }

    #[DataProvider('densities')]
    public function testChangingTheTerminalSchemeUpdatesTheSameDocumentAcrossFrames(Density $density)
    {
        $view = new HtmlBuilder()->build('<p style="color:light-dark(red,blue)">Fixed</p>');
        $document = $view->getDocument();
        $paragraph = $document->querySelector('p');
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $stream = '';
        try {
            $tui->start();
            foreach ([ColorScheme::Dark, ColorScheme::Light, ColorScheme::Dark] as $scheme) {
                $view->getRoot()->setMediaContext(new MediaContext(40, 10, $scheme, $density));
                $tui->requestRender();
                $tui->processRender();
                $result = $view->getSession()->render();
                self::assertSame(ColorScheme::Dark === $scheme ? '#0000ff' : '#ff0000', $result->getComputedStyle($paragraph)['color']);
                self::assertSame($paragraph, $document->querySelector('p'));
                self::assertSame($source, $document->saveHtml());
                $stream .= $terminal->consumeOutput();
                $found = [];
                foreach (TerminalCellSnapshot::normalize($stream, 40, 10) as $row) {
                    foreach ($row as $cell) {
                        if ('F' === $cell[0]) {
                            $found[] = $cell[1];
                        }
                    }
                }
                self::assertSame([ColorScheme::Dark === $scheme ? [0, 0, 255] : [255, 0, 0]], $found);
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    public static function profiles(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (ColorScheme::cases() as $scheme) {
                yield $density->value.' '.$scheme->value => [$density, $scheme];
            }
        }
    }

    private function check(Density $density, ColorScheme $scheme, HtmlBuilder $builder, string $html, string $defaultColor, string $rootScheme): void
    {
        $view = $builder->build($html);
        $source = $view->getDocument()->saveHtml();
        $view->getRoot()->setMediaContext(new MediaContext(40, 10, $scheme, $density));
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            self::assertSame($defaultColor, $result->getComputedStyle($view->getById('default'))['color']);
            self::assertSame('#ff0000', $result->getComputedStyle($view->getById('normal'))['color']);
            self::assertSame($rootScheme, $result->getComputedStyle($view->getDocument()->documentElement)['color-scheme'] ?? 'normal');
            self::assertSame($source, $view->getDocument()->saveHtml());
            $cells = TerminalCellSnapshot::normalize($terminal->consumeOutput(), 40, 10);
            $found = [];
            foreach ($cells as $row) {
                foreach ($row as $cell) {
                    if (\in_array($cell[0], ['D', 'N'], true)) {
                        $found[$cell[0]] = $cell[1];
                    }
                }
            }
            self::assertSame(['D' => '#0000ff' === $defaultColor ? [0, 0, 255] : [255, 0, 0], 'N' => [255, 0, 0]], $found);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
