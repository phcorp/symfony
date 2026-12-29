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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class BrowserTransitionTimingTest extends TestCase
{
    #[DataProvider('transitionSamples')]
    public function testTransitionSamplesKeepTheirDelayAndBrowserTiming(string $curve, float $time, float $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><p style="opacity:0;transition:opacity 1s '.$curve.' .1s">Transition</p>', new RenderingContext(160, 160));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $session->advance(.2);
        $p->setAttribute('style', 'opacity:1;transition:opacity 1s '.$curve.' .1s');
        $session->render();
        $session->advance($time);
        $this->assertEqualsWithDelta($expected, (float) $session->render()->getComputedStyle($p)['opacity'], .000001);
    }

    public static function transitionSamples(): array
    {
        return [
            'linear@0' => ['linear', 0, 0],
            'linear@0.1' => ['linear', 0.1, 0],
            'linear@0.131249' => ['linear', 0.131249, 0.031249],
            'linear@0.131251' => ['linear', 0.131251, 0.031251],
            'linear@0.6' => ['linear', 0.6, 0.5],
            'linear@1' => ['linear', 1, 0.9],
            'linear@1.1' => ['linear', 1.1, 1],
            'steps(3,end)@0' => ['steps(3,end)', 0, 0],
            'steps(3,end)@0.1' => ['steps(3,end)', 0.1, 0],
            'steps(3,end)@0.131249' => ['steps(3,end)', 0.131249, 0],
            'steps(3,end)@0.131251' => ['steps(3,end)', 0.131251, 0],
            'steps(3,end)@0.6' => ['steps(3,end)', 0.6, 0.333333],
            'steps(3,end)@1' => ['steps(3,end)', 1, 0.666667],
            'steps(3,end)@1.1' => ['steps(3,end)', 1.1, 1],
            'ease-in@0' => ['ease-in', 0, 0],
            'ease-in@0.1' => ['ease-in', 0.1, 0],
            'ease-in@0.131249' => ['ease-in', 0.131249, 0.00178274],
            'ease-in@0.131251' => ['ease-in', 0.131251, 0.00178296],
            'ease-in@0.6' => ['ease-in', 0.6, 0.315357],
            'ease-in@1' => ['ease-in', 1, 0.839428],
            'ease-in@1.1' => ['ease-in', 1.1, 1],
        ];
    }
}
