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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

class NativeComboboxOpenStateTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testNativeOpeningClosingAndReopeningReachTheSemanticInputOnly(Density $density)
    {
        foreach (['l' => true, 'l,down' => true, 'l,escape' => false, 'l,escape,down' => true] as $keys => $open) {
            foreach ([false, true] as $important) {
                $html = $this->html($important);
                [$style, $cityState, $otherState] = $this->computed($html, explode(',', $keys), $density);
                self::assertSame($open, \in_array('open', $cityState, true));
                self::assertNotContains('open', $otherState);
                self::assertSame($open ? 'cyan' : '#e5e5e5', $style['border-top-color']);
                $options = ['columns' => 40, 'rows' => 15, 'density' => $density->value, 'focus' => '#city', 'keys' => $keys];
                $cells = TerminalCellSnapshot::normalize(NativeDocumentScenario::render($html, $options), 40, 15);
                self::assertSame(['─', $open ? [0, 255, 255] : [229, 229, 229], [0, 0, 0], ''], $cells[0][5]);
            }
        }
    }

    #[DataProvider('provideDensities')]
    public function testInlineBorderShorthandResetWinsOverTheNormalOpenRule(Density $density)
    {
        foreach (['input[list]:open', '#city:open', 'body input#city[list]:open'] as $selector) {
            $html = str_replace(['border-color:cyan!important', 'input[list]:open'], ['border-color:cyan', $selector], $this->html(true));
            [$style, $cityState] = $this->computed($html, ['l'], $density);
            self::assertContains('open', $cityState);
            self::assertSame('#e5e5e5', $style['border-top-color']);
            $options = ['columns' => 40, 'rows' => 15, 'density' => $density->value, 'focus' => '#city', 'keys' => 'l'];
            $cells = TerminalCellSnapshot::normalize(NativeDocumentScenario::render($html, $options), 40, 15);
            self::assertSame(['─', [229, 229, 229], [0, 0, 0], ''], $cells[0][5]);
        }
    }

    #[DataProvider('provideProfiles')]
    public function testBorderShorthandUsesTheConfiguredForegroundWhileThePickerIsOpen(Density $density, string $foreground, array $rgb)
    {
        $html = str_replace('border-color:cyan!important', 'border-color:cyan', $this->html(true));
        [$style, $cityState, $otherState, $cells] = $this->computed($html, ['l'], $density, ['canvastext' => $foreground]);
        self::assertContains('open', $cityState);
        self::assertNotContains('open', $otherState);
        self::assertSame($foreground, $style['color']);
        self::assertSame($foreground, $style['border-top-color']);
        self::assertSame(['─', $rgb, [0, 0, 0], ''], $cells[0][5]);
    }

    public static function provideDensities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    public static function provideProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' default' => [$density, '#e5e5e5', [229, 229, 229]];
            yield $density->value.' configured' => [$density, '#123456', [18, 52, 86]];
            yield $density->value.' white' => [$density, '#ffffff', [255, 255, 255]];
        }
    }

    private function html(bool $important): string
    {
        return '<style>'.($important ? '' : 'input[list]{border:1px solid}').'input[list]:open{border-color:cyan'.($important ? '!important' : '').'}</style><label for="city">City</label><input id="city" list="cities" style="'.($important ? 'border:1px solid;' : '').'max-width:24ch"><datalist id="cities"><option>Paris</option><option>Lyon</option><option>Lille</option></datalist><input id="other">';
    }

    private function computed(string $html, array $keys, Density $density, array $colors = []): array
    {
        $view = new HtmlBuilder(new RenderingContext(320, 240, null, null, null, null, [], null, $colors))->build($html);
        $view->getRoot()->setMediaContext((new MediaContext(40, 15))->withDensity($density))->setDensity($density);
        $source = $view->getDocument()->saveHtml();
        $terminal = new VirtualTerminal(40, 15);
        $tui = new Tui(null, $terminal);
        try {
            $view->mount($tui);
            $view->getSession()->focus($view->querySelector('#city'));
            $tui->processRender();
            foreach ($keys as $key) {
                $tui->handleInput(match ($key) {
                    'down' => "\x1b[B", 'escape' => "\x1b", default => $key,
                });
                $tui->processRender();
            }
            $result = $view->getSession()->render();
            $city = $result->getDocument()->getElementById('city');
            $other = $result->getDocument()->getElementById('other');
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($view->getById('city'), $city);
            self::assertSame($view->getById('other'), $other);

            return [$result->getComputedStyle($city), $result->getBounds($city, 'picker') ? ['open'] : [], $result->getBounds($other, 'picker') ? ['open'] : [], TerminalCellSnapshot::normalize($terminal->getOutput(), 40, 15)];
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
