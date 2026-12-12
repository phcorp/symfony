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
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class HtmlBuilderHorizontalRuleTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTheTerminalRuleUsesOneFlowRow(Density $density)
    {
        $view = (new HtmlBuilder())->build('<div>Before</div><hr><div>After</div>');
        $view->getRoot()->setMediaContext(new MediaContext(20, 8, ColorScheme::Light, $density));
        $lines = array_map(static fn (string $line) => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(20, 8, null, null, true)));
        self::assertSame(array_pad(['Before', str_repeat('─', 20), 'After'], 8, ''), $lines);
    }

    #[DataProvider('densities')]
    public function testAuthoredWidthAndMarginsOverrideTerminalPolicy(Density $density)
    {
        $view = (new HtmlBuilder())->build('<style>hr{width:4ch;margin-block:1lh;border-top:1px solid red}</style><div>Before</div><hr><div>After</div>');
        $view->getRoot()->setMediaContext(new MediaContext(20, 8, ColorScheme::Light, $density));
        $lines = array_map(static fn (string $line) => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(20, 8, null, null, true)));
        self::assertSame(array_pad(['Before', '', '────', '', 'After'], 8, ''), $lines);
        $hr = $view->querySelector('hr');
        self::assertSame('red', $view->getSession()->render()->getComputedStyle($hr)['border-top-color']);
    }

    #[DataProvider('densities')]
    public function testTheRuleFillsTheRequestedWidthAndDoesNotPaintAnEmptySurface(Density $density)
    {
        $view = (new HtmlBuilder())->build('<hr>');
        $view->getRoot()->setMediaContext((new MediaContext(5, 3))->withDensity($density))->setDensity($density);
        $lines = array_map(static fn (string $line) => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(5, 3, null, null, true)));
        self::assertSame(['─────', '', ''], $lines);
        self::assertSame('', implode('', $view->getRoot()->render(new RenderContext(0, 3, null, null, true))));
    }

    #[DataProvider('densities')]
    public function testCustomRuleCharactersUseTheNativeLeafAllocation(Density $density)
    {
        $view = new HtmlBuilder()->build('<app-rule style="display:block;width:100%"></app-rule>');
        $view->getRoot()->setMediaContext((new MediaContext(3, 3))->withDensity($density))->setDensity($density);
        $element = $view->querySelector('app-rule');
        $source = $view->getDocument()->saveHtml();
        $native = new class('=') extends \Symfony\Component\Tui\Widget\AbstractWidget {
            public function __construct(private readonly string $character)
            {
            }

            public function render(RenderContext $context): array
            {
                return [str_repeat($this->character, $context->getColumns())];
            }
        };
        $view->getNativeContentRegistry()->register($element, $native);
        $lines = array_map(static fn (string $line) => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(3, 3, null, null, true)));
        self::assertSame(['===', '', ''], $lines);
        self::assertSame('', implode('', $view->getRoot()->render(new RenderContext(0, 3, null, null, true))));
        self::assertSame($native, $view->getNativeContentRegistry()->getWidget($element));
        self::assertSame($element, $view->querySelector('app-rule'));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function densities(): iterable
    {
        yield 'regular' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
