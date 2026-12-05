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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class HtmlBuilderTruncateTest extends TestCase
{
    public function testTruncatingText()
    {
        $view = (new HtmlBuilder())->build('<tui-text truncate>long</tui-text>');
        $element = $view->querySelector('tui-text');
        self::assertSame('<tui-text truncate="">long</tui-text>', $view->getDocument()->saveHtml($element));
        $lines = $view->getRoot()->render(new RenderContext(3, 4, null, null, true));
        self::assertSame('long', $element->textContent);
        self::assertSame('lo…', AnsiUtils::stripAnsiCodes($lines[0]));
        self::assertSame(16.0, $view->getSession()->render()->getBounds($element)[0]->height);
        self::assertSame(['', '', ''], array_map(static fn (string $line): string => trim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 1)));
        self::assertNull($view->getNativeContentRegistry()->getWidget($element));
    }

    public function testAuthorRulesOverrideTheTruncatePresentation()
    {
        $view = (new HtmlBuilder())->build('<style>tui-text{white-space:normal;overflow:visible;overflow-wrap:anywhere;text-overflow:clip}</style><tui-text truncate>long</tui-text>');
        $lines = $view->getRoot()->render(new RenderContext(3, 4, null, null, true));
        $element = $view->querySelector('tui-text');
        $style = $view->getSession()->render()->getComputedStyle($element);
        self::assertSame('clip', $style['text-overflow']);
        self::assertSame('normal', $style['white-space']);
        self::assertSame(['lon', 'g'], array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 0, 2)));
        self::assertTrue($element->hasAttribute('truncate'));
        self::assertNull($view->getNativeContentRegistry()->getWidget($element));
    }
}
