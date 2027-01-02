<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class RetainedTerminalValueTest extends TestCase
{
    #[DataProvider('provideTerminalColors')]
    public function testColorAndAlphaAppearInTheActualTerminalFrame(string $value, array $expected, string $scheme, array $aliases)
    {
        $paint = self::paint($value, $scheme, $aliases);
        $this->assertSame('X', $paint['cells'][0][0][0]);
        $this->assertSame($expected, $paint['cells'][0][0][1]);
    }

    public static function provideTerminalColors(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/RetiredTerminalValueColors.json'), true, 512, \JSON_THROW_ON_ERROR) as $name => $row) {
            $aliases = 'explicit-context-tailwind' === $row['route'] ? [$row['value'] => '#10b981'] : [];
            yield $name => [$row['value'], $row['expectedRgb'], $row['scheme'], $aliases];
        }
    }

    public function testTailwindNamesAreAnExplicitAliasRatherThanABuiltInStylesheet()
    {
        $this->assertSame([18, 52, 86], self::paint('emerald-500')['cells'][0][0][1]);
        $this->assertSame([16, 185, 129], self::paint('emerald-500', 'dark', ['emerald-500' => '#10b981'])['cells'][0][0][1]);
    }

    public function testStandardCssNamesWinOverLegacyPaletteMeanings()
    {
        foreach (['red' => ['#cd0000', [255, 0, 0]], 'blue' => ['#0000ee', [0, 0, 255]], 'gray' => ['#7f7f7f', [128, 128, 128]]] as $value => [$alias, $expected]) {
            $this->assertSame($expected, self::paint($value, 'dark', [$value => $alias])['cells'][0][0][1]);
        }
    }

    public function testTransparentPaintAndCssResetKeywordsHaveTheirActualEffects()
    {
        $this->assertSame([], self::paint('transparent')['cells']);
        $this->assertSame([18, 52, 86], self::paint('none')['cells'][0][0][1]);
        $this->assertSame([229, 229, 229], self::paint('initial')['cells'][0][0][1]);
        $this->assertSame([255, 255, 255], self::paint('white')['cells'][0][0][1]);
    }

    private static function paint(string $value, string $scheme = 'dark', array $aliases = []): array
    {
        $background = 'light' === $scheme ? '#ffffff' : '#000000';
        $context = new RenderingContext(640, 192, null, null, null, null, [], null, $aliases);
        $view = new HtmlBuilder($context)->build('<!doctype html><style>html,body,p{margin:0;background:'.$background.'}p{font:16px/16px monospace;white-space:pre;color:#123456}#b{color:'.$value.'}</style><p><span id="b">X</span></p>');
        $media = new MediaContext('light' === $scheme ? ColorScheme::Light : ColorScheme::Dark);
        $lines = $view->getRoot()->setMediaContext($media)->render(new RenderContext(8, 2));
        $cells = TerminalCellSnapshot::normalize(implode("\n", $lines), 8, 2, [255, 255, 255], 'light' === $scheme ? [255, 255, 255] : [0, 0, 0]);

        return ['cells' => $cells];
    }
}
