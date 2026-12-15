<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AnchorLengthPolicyTest extends TestCase
{
    #[DataProvider('policies')]
    public function testPositionTryKeepsTheRenderingContextLengthPolicy(bool $allow, float $height)
    {
        $html = '<!doctype html><style>*{margin:0;padding:0;border:0;font:16px/16px monospace}#a{anchor-name:--a;width:10px;height:10px;margin-left:80px;margin-top:20px}@position-try --short{position-area:left;width:8px;height:1}.tip{position:fixed;position-anchor:--a;position-area:right;width:30px;position-try-fallbacks:--short}</style><div id="a"></div><div class="tip">AA BB</div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(100, 100, null, null, null, null, [], '', [], null, null, null, $allow));
        $target = $session->getDocument()->querySelector('.tip');
        $source = $session->getDocument()->saveHtml();
        $bounds = $session->render()->getBounds($target)[0];
        $this->assertSame(72., $bounds->x);
        $this->assertSame($allow ? 24.5 : 9., $bounds->y);
        $this->assertSame(8., $bounds->width);
        $this->assertSame($height, $bounds->height);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function policies(): iterable
    {
        yield 'standard' => [false, 32.];
        yield 'explicit-unitless-context' => [true, 1.];
    }
}
