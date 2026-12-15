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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class TextOverflowEllipsisTest extends TestCase
{
    public function testStandardCssEllipsisPreservesTheSourceAndPaintsTheMarker()
    {
        $metrics = new TerminalTextMeasurer();
        $result = (new HtmlRenderer())->render('<div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">longer</div>', new RenderingContext(24, 16, $metrics, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}'));
        $this->assertSame('longer', $result->getDocument()->querySelector('div')->textContent);
        $this->assertSame('ellipsis', $result->getComputedStyle($result->getDocument()->querySelector('div'))['text-overflow']);
        $lines = (new DisplayListRenderer($metrics))->render($result->getDisplayList(), 3, 1);
        $this->assertSame('lo…', AnsiUtils::stripAnsiCodes($lines[0]));
    }

    public function testElidedCharactersCannotCastNegativeOffsetShadows()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(24, 16, $metrics, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}');
        $renderer = new HtmlRenderer();
        $style = 'width:24px;white-space:nowrap;overflow:hidden;text-shadow:-16px 0 red;-webkit-text-fill-color:transparent';
        $ellipsed = $renderer->render('<div style="'.$style.';text-overflow:ellipsis">longer</div>', $context);
        $control = $renderer->render('<div style="'.$style.'">lo…</div>', $context);
        $backend = new DisplayListRenderer($metrics);
        $actual = $backend->render($ellipsed->getDisplayList(), 3, 1);
        $expected = $backend->render($control->getDisplayList(), 3, 1);
        $this->assertSame($expected, $actual);
        $this->assertSame('…', trim(AnsiUtils::stripAnsiCodes($actual[0])));
    }
}
