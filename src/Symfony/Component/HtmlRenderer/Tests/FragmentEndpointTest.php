<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FragmentEndpointTest extends TestCase
{
    #[DataProvider('provideEndpoints')]
    public function testIdNavigationUsesBlockStartWithoutChangingInlineNearest(bool $horizontalOnly, bool $reduced)
    {
        $session = (new HtmlRenderer())->createSession(self::source($horizontalOnly), new RenderingContext(500, 300, null, null, null, null, ['prefers-reduced-motion' => $reduced ? 'reduce' : 'no-preference']));
        $document = $session->getDocument();
        $before = $document->saveHtml();
        $box = $document->getElementById('box');
        $target = $document->getElementById('end');
        $this->assertTrue($session->navigate('#end'));
        $this->assertSame([36.0, $horizontalOnly ? 0.0 : 320.0], $session->getScroll($box));
        $this->assertSame($target, $session->getTarget());
        $this->assertSame($before, $document->saveHtml());
        $this->assertFalse($session->isAnimating());
    }

    public static function provideEndpoints(): iterable
    {
        yield [false, false];
        yield [false, true];
        yield [true, false];
    }

    public function testPublicRevealAndFocusRetainNearestAlignment()
    {
        $session = (new HtmlRenderer())->createSession(self::source(), new RenderingContext(500, 300));
        $box = $session->getDocument()->getElementById('box');
        $target = $session->getDocument()->getElementById('end');
        $session->scrollIntoView($target);
        $this->assertSame([36.0, 272.0], $session->getScroll($box));
        $session->scroll($box, 0, 0);
        $session->focus($target);
        $this->assertSame([36.0, 272.0], $session->getScroll($box));
        $this->assertSame($target, $session->getFocusedElement());
    }

    #[DataProvider('provideTextFragmentScrolls')]
    public function testTextFragmentCentersTheTopOfTheLineWhereItsMatchStarts(string $font, string $paragraph, string $directive, float $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body,p{margin:0;font:'.$font.' monospace}#box{height:64px;overflow:auto}.before{height:320px}.after{height:320px}</style><div id="box"><div class="before"></div>'.$paragraph.'<div class="after"></div></div>', new RenderingContext(500, 300));
        $box = $session->getDocument()->getElementById('box');
        $this->assertTrue($session->navigate(':~:text='.$directive));
        $this->assertSame([0.0, $expected], $session->getScroll($box));
        $this->assertSame($session->getDocument()->querySelector('p'), $session->getTarget());
    }

    public static function provideTextFragmentScrolls(): iterable
    {
        // Chrome scrolls one pixel less in each case: its monospace glyphs are 19px tall, so their top sits 1.5px higher than with a 16px font box
        yield 'one line, Chrome 287' => ['16px/16px', '<p>The end</p>', 'The%20end', 288.0];
        yield 'half leading above the glyphs, Chrome 303' => ['16px/48px', '<p>The end</p>', 'The%20end', 304.0];
        yield 'a range over four lines keeps its first line, Chrome 287' => ['16px/16px', '<p style="width:40px">aaaa bbbb cccc dddd</p>', 'aaaa,dddd', 288.0];
        yield 'a match on the fourth line, Chrome 335' => ['16px/16px', '<p style="width:40px">aaaa bbbb cccc dddd</p>', 'dddd', 336.0];
        yield 'below the padding, Chrome 307' => ['16px/16px', '<p style="padding-top:20px">The end</p>', 'The%20end', 308.0];
    }

    public function testDetachedTargetsStillFailTheExistingRevealValidation()
    {
        $session = (new HtmlRenderer())->createSession(self::source(), new RenderingContext(500, 300));
        $target = $session->getDocument()->getElementById('end');
        $session->render();
        $session->onInvalidation(static function () use ($target): void { $target->remove(); });
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^The scroll target must be connected to this document\.$/D');
        $session->navigate('#end');
    }

    #[DataProvider('provideNonHorizontalChains')]
    public function testNonHorizontalChainsKeepTheirExistingNearestBehavior(string $extra)
    {
        $session = (new HtmlRenderer())->createSession(self::source(false, $extra), new RenderingContext(500, 300));
        $box = $session->getDocument()->getElementById('box');
        $this->assertTrue($session->navigate('#end'));
        $this->assertSame([36.0, 272.0], $session->getScroll($box));
    }

    public static function provideNonHorizontalChains(): iterable
    {
        yield 'target' => ['#end{writing-mode:vertical-rl}'];
        yield 'outer-ancestor' => ['body{writing-mode:vertical-rl}#box{writing-mode:horizontal-tb}'];
        yield 'intermediate-ancestor' => ['#content{writing-mode:vertical-lr}#end{writing-mode:horizontal-tb}'];
    }

    private static function source(bool $horizontalOnly = false, string $extra = ''): string
    {
        return '<!doctype html><style>html,body{margin:0}'
            .'#box{width:100px;height:64px;overflow-x:auto;overflow-y:'.($horizontalOnly ? 'hidden' : 'auto').'}'
            .'#content{width:400px;height:'.($horizontalOnly ? '16' : '500').'px;position:relative}'
            .'#end{position:absolute;left:120px;top:'.($horizontalOnly ? '0' : '320').'px;width:16px;height:16px}'
            .$extra.'</style><div id="box"><div id="content"><div id="end" tabindex="0">The end</div></div></div>';
    }
}
