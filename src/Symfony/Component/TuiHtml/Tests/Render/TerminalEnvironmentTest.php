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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class TerminalEnvironmentTest extends TestCase
{
    #[DataProvider('provideEnvironmentValues')]
    public function testTerminalCapabilitiesAndCallerOverridesReachCss(string $value, string $property, array $environment, float $expected)
    {
        $context = new RenderingContext(640, 192, null, null, null, null, ['environment' => $environment]);
        $view = new HtmlBuilder($context)->build('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#b{--inset:env(safe-area-inset-top);width:1ch;height:1lh;'.$property.':'.$value.'}</style><div id="b"></div>');
        $view->getRoot()->setMediaContext(new MediaContext())->render(new RenderContext(80, 12));
        $bounds = $view->getSession()->render()->getBounds($view->getById('b'))[0];
        $this->assertSame($expected, 'width' === $property ? $bounds->width : $bounds->height);
    }

    public static function provideEnvironmentValues(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/RetiredTerminalEnvironment.json'), true, 512, \JSON_THROW_ON_ERROR) as $name) {
            yield $name => ['calc(env('.$name.') + 2ch)', 'width', [], 16.0];
        }
        yield 'terminal safe area' => ['calc(env(safe-area-inset-left) + 2ch)', 'width', [], 16.0];
        yield 'known keyboard value beats fallback' => ['calc(env(KEYBOARD-INSET-HEIGHT, 3ch) + 2ch)', 'width', [], 16.0];
        yield 'unknown environment uses fallback' => ['calc(env(titlebar-area-x, 4ch) + 2ch)', 'width', [], 48.0];
        yield 'custom property uses environment' => ['calc(var(--inset) + 1lh)', 'height', [], 16.0];
        yield 'caller override retained' => ['calc(env(safe-area-inset-left) + 2ch)', 'width', ['safe-area-inset-left' => '3ch'], 40.0];
        yield 'partial override keeps other defaults' => ['calc(env(safe-area-inset-left) + env(keyboard-inset-height, 5ch) + 2ch)', 'width', ['safe-area-inset-left' => '3ch'], 40.0];
        yield 'caller may supply otherwise unknown value' => ['calc(env(titlebar-area-x, 4ch) + 2ch)', 'width', ['titlebar-area-x' => '1ch'], 24.0];
    }
}
