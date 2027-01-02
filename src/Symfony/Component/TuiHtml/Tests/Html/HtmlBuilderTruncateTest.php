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
        $this->assertSame('<tui-text truncate="">long</tui-text>', $view->getDocument()->saveHtml($element));
        $lines = $view->getRoot()->render(new RenderContext(3, 4, null, null, true));
        $this->assertSame('long', $element->textContent);
        $this->assertSame('lo…', AnsiUtils::stripAnsiCodes($lines[0]));
        $this->assertSame(16.0, $view->getSession()->render()->getBounds($element)[0]->height);
        $this->assertSame(['', '', ''], \array_map(static fn (string $line): string => trim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 1)));
        $this->assertNull($view->getNativeContentRegistry()->getWidget($element));
    }

    public function testAuthorRulesOverrideTheTruncatePresentation()
    {
        $view = (new HtmlBuilder())->build('<style>tui-text{white-space:normal;overflow:visible;overflow-wrap:anywhere;text-overflow:clip}</style><tui-text truncate>long</tui-text>');
        $lines = $view->getRoot()->render(new RenderContext(3, 4, null, null, true));
        $element = $view->querySelector('tui-text');
        $style = $view->getSession()->render()->getComputedStyle($element);
        $this->assertSame('clip', $style['text-overflow']);
        $this->assertSame('normal', $style['white-space']);
        $this->assertSame(['lon', 'g'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 0, 2)));
        $this->assertTrue($element->hasAttribute('truncate'));
        $this->assertNull($view->getNativeContentRegistry()->getWidget($element));
    }
}
