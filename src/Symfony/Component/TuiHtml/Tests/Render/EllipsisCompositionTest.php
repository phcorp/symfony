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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class EllipsisCompositionTest extends TestCase
{
    public function testOwnerTranslationAndNegativeShadowComposeLikeLiteralText()
    {
        $style = 'width:24px;white-space:nowrap;overflow:hidden;transform:translateX(20px);text-shadow:-16px 0 red;-webkit-text-fill-color:transparent';
        $this->assertSame($this->paint('<div style="'.$style.'">lo…</div>'), $this->paint('<div style="'.$style.';text-overflow:ellipsis">longer</div>'));
    }

    #[DataProvider('overlapLevels')]
    public function testRelativeLayersOverlapAtTheOwnersInlinePaintLevel(string $level)
    {
        $style = 'position:relative;z-index:0;width:24px;white-space:nowrap;overflow:hidden;background:white';
        $target = '<div style="'.$style.';text-overflow:ellipsis">a<span style="position:relative;left:4px;z-index:'.$level.';background:lime">bcdef</span></div>';
        $control = '<div style="'.$style.'">a…<span style="position:absolute;left:12px;top:0;width:40px;height:16px;background:lime;z-index:'.$level.'"></span></div>';
        $this->assertSame($this->paint($control), $this->paint($target));
    }

    public static function overlapLevels(): iterable
    {
        yield 'positive' => ['2'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
    }

    public function testOpacityCompositeOverlapsWithoutOwningTheMarker()
    {
        $style = 'position:relative;z-index:0;width:24px;white-space:nowrap;overflow:hidden;background:white';
        $target = '<div style="'.$style.';text-overflow:ellipsis">a<span style="position:relative;left:4px;opacity:.2;background:lime">bcdef</span></div>';
        $control = '<div style="'.$style.'">a…<span style="position:absolute;left:12px;top:0;width:40px;height:16px;background:lime;opacity:.2"></span></div>';
        $this->assertSame($this->paint($control), $this->paint($target));
    }

    public function testPositiveDescendantInsideNegativeContextStaysBelowTheMarker()
    {
        $style = 'position:relative;z-index:0;width:24px;white-space:nowrap;overflow:hidden;background:white';
        $target = '<div style="'.$style.';text-overflow:ellipsis">a<span style="position:relative;left:4px;z-index:-1"><span style="position:relative;z-index:3;background:lime">bcdef</span></span></div>';
        $control = '<div style="'.$style.'">a…<span style="position:absolute;left:12px;top:0;width:40px;height:16px;background:lime;z-index:-1"></span></div>';
        $this->assertSame($this->paint($control), $this->paint($target));
    }

    public function testAbsoluteOverlayKeepsItsPaintOrderOverTheMarker()
    {
        $style = 'position:relative;z-index:0;width:24px;white-space:nowrap;overflow:hidden';
        $overlay = '<span style="position:absolute;left:8px;top:0;width:8px;height:16px;background:red;z-index:3"></span>';
        $this->assertSame($this->paint('<div style="'.$style.'">lo…'.$overlay.'</div>'), $this->paint('<div style="'.$style.';text-overflow:ellipsis">longer'.$overlay.'</div>'));
    }

    public function testPositionedSiblingKeepsItsPaintOrderOverTheMarker()
    {
        $overlay = '<span style="position:absolute;left:8px;top:0;width:8px;height:16px;background:red;z-index:3"></span>';
        $style = 'width:24px;white-space:nowrap;overflow:hidden';
        $control = '<div style="position:relative"><div style="'.$style.'">lo…</div>'.$overlay.'</div>';
        $target = '<div style="position:relative"><div style="'.$style.';text-overflow:ellipsis">longer</div>'.$overlay.'</div>';
        $this->assertSame($this->paint($control), $this->paint($target));
    }

    private function paint(string $html): array
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(80, 32, $metrics, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}');
        $result = (new HtmlRenderer())->render($html, $context);

        return (new DisplayListRenderer($metrics))->render($result->getDisplayList(), 10, 2);
    }
}
