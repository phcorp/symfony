<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class IntrinsicHeightEndpointTest extends TestCase
{
    #[DataProvider('provideEndpoints')]
    public function testIntrinsicHeightKeepsUsedChromeAndTrailingMargins(string $extra, float $start, float $middle, float $end)
    {
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#box{interpolate-size:allow-keywords;height:32px;width:240px;box-sizing:border-box;transition:height .3s linear;'.$extra.'}#box.open{height:auto}p{height:16px;margin:16px 0}</style><div id="box"><p>one</p><p>two</p><p>three</p><p>four</p></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(480, 320, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $box = $session->getDocument()->getElementById('box');
        $this->assertSame($start, $session->render()->getBounds($box)[0]->height);
        $box->className = 'open';
        $this->assertSame($start, $session->render()->getBounds($box)[0]->height);
        $session->advance(.15);
        $result = $session->render();
        $this->assertEqualsWithDelta($middle, $result->getBounds($box)[0]->height, 1e-9);
        $this->assertSame($box, $result->getDocument()->getElementById('box'));
        $session->advance(.149);
        // Truncated to layout units of 1/64 pixel, like Chrome's 111.71875px for the 111.7333px of collapsing margins
        $this->assertEqualsWithDelta(floor(($start + ($end - $start) * 299 / 300) * 64) / 64, $session->render()->getBounds($box)[0]->height, 1e-9);
        $session->advance(.001);
        $result = $session->render();
        $this->assertSame('auto', $result->getComputedStyle($box)['height']);
        $this->assertSame($end, $result->getBounds($box)[0]->height);
        $this->assertFalse($session->isAnimating());
    }

    public function testExplicitMinimumAndMaximumRemainUsedConstraints()
    {
        foreach (['max-height:100px' => [32., 88., 100.], 'min-height:160px' => [160., 160., 160.]] as $constraint => [$start, $middle, $end]) {
            $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}#box{height:32px;overflow:hidden;interpolate-size:allow-keywords;transition:height .3s linear;'.$constraint.'}#box.open{height:auto}</style><div id="box"><div style="height:144px"></div></div>', new RenderingContext(480, 320, null, null, null, null, [], ''));
            $box = $session->getDocument()->getElementById('box');
            $this->assertSame($start, $session->render()->getBounds($box)[0]->height);
            $box->className = 'open';
            $session->render();
            $session->advance(.15);
            $this->assertSame($middle, $session->render()->getBounds($box)[0]->height);
            $session->advance(.15);
            $this->assertSame($end, $session->render()->getBounds($box)[0]->height);
        }
    }

    public function testAuthoredInternalLookingPropertyCannotReplaceTheNaturalEndpoint()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>#box{height:0;interpolate-size:allow-keywords;-renderer-intrinsic-height:999;transition:height 1s linear}#box.open{height:auto}</style><div id="box"><div style="height:40px"></div></div>', new RenderingContext(480, 320));
        $box = $session->getDocument()->getElementById('box');
        $session->render();
        $box->className = 'open';
        $session->render();
        $session->advance(.5);
        $this->assertSame(20., $session->render()->getBounds($box)[0]->height);
    }

    public static function provideEndpoints(): array
    {
        return [
            'collapsing margins' => ['', 32., 72., 112.],
            'bottom padding' => ['padding-bottom:16px', 32., 88., 144.],
            'top border' => ['border-top:16px solid', 32., 88., 144.],
            'bottom border' => ['border-bottom:16px solid', 32., 88., 144.],
            'overflow boundary' => ['overflow:hidden', 32., 88., 144.],
            'content box' => ['overflow:hidden;box-sizing:content-box;border:16px solid', 64., 120., 176.],
            'border box' => ['overflow:hidden;border:16px solid', 32., 104., 176.],
            'oversized fixed height' => ['overflow:hidden;height:240px', 240., 192., 144.],
        ];
    }
}
