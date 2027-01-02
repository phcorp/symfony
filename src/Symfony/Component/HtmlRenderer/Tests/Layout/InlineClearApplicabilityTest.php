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

final class InlineClearApplicabilityTest extends TestCase
{
    #[DataProvider('provideInlineCases')]
    public function testNonFloatingInlineClearIsIgnored(string $display)
    {
        $none = $this->bounds($display, 'none', 'none');
        $both = $this->bounds($display, 'none', 'both');
        $this->assertSame($none, $both);
    }

    #[DataProvider('provideFloatingCases')]
    public function testFloatingInlineRolesStillHonorClear(string $display, string $side)
    {
        $none = $this->bounds($display, $side, 'none');
        $both = $this->bounds($display, $side, 'both');
        $this->assertSame(0.0, $none[1]);
        $this->assertSame(48.0, $both[1]);
        $this->assertSame('left' === $side ? 0.0 : 80.0, $both[0]);
    }

    public static function provideInlineCases(): iterable
    {
        foreach (['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby'] as $d) {
            yield $d => [$d];
        }
    }

    public static function provideFloatingCases(): iterable
    {
        foreach (self::provideInlineCases() as [$d]) {
            foreach (['left', 'right'] as $s) {
                yield $d.' '.$s => [$d, $s];
            }
        }
    }

    #[DataProvider('provideBreakCases')]
    public function testBreakClearKeepsItsIndependentLineBreakBranch(string $clear, float $expected)
    {
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}main{display:flow-root;width:160px}</style><main><div style="float:left;width:40px;height:48px">F</div>A<br style="clear:'.$clear.'"><span id="subject">S</span></main>';
        $r = (new HtmlRenderer())->render($html, new RenderingContext(200, 200, null, null, null, null, [], ''));
        $this->assertSame($expected, $r->getBounds($r->getDocument()->getElementById('subject'))[0]->y);
    }

    public static function provideBreakCases(): iterable
    {
        yield 'none' => ['none', 16.0];
        yield 'left' => ['left', 48.0];
        yield 'right' => ['right', 16.0];
        yield 'both' => ['both', 48.0];
    }

    private function bounds(string $display, string $float, string $clear): array
    {
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}main{display:flow-root;width:160px}</style><main><div style="float:left;width:40px;height:48px">F</div><span id="subject" style="display:'.$display.';float:'.$float.';clear:'.$clear.';width:80px;height:16px;vertical-align:top">S</span></main>';
        $r = (new HtmlRenderer())->render($html, new RenderingContext(200, 200, null, null, null, null, [], ''));
        $e = $r->getDocument()->getElementById('subject');
        $b = $r->getBounds($e)[0];
        $this->assertSame($clear, $r->getComputedStyle($e)['clear']);
        $this->assertSame('S', $e->textContent);

        return [$b->x, $b->y, $b->width, $b->height];
    }
}
