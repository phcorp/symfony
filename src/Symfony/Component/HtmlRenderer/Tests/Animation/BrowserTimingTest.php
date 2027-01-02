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

final class BrowserTimingTest extends TestCase
{
    #[DataProvider('animationSamples')]
    public function testAnimationSamplesUseContinuousBrowserTiming(string $curve, float $time, float $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes fade{from{opacity:0}to{opacity:1}}p{animation:fade 1s '.$curve.' .1s both}</style><p>Animated</p>', new RenderingContext(160, 160));
        $paragraph = $session->getDocument()->querySelector('p');
        $session->render();
        $session->advance($time);
        $this->assertEqualsWithDelta($expected, (float) $session->render()->getComputedStyle($paragraph)['opacity'], 0.000001);
    }

    #[DataProvider('animationSamples')]
    public function testEasingSamplesMatchBrowserTimingBeforeSerialization(string $curve, float $time, float $expected)
    {
        $progress = max(0.0, min(1.0, $time - .1));
        $this->assertEqualsWithDelta($expected, \Symfony\Component\HtmlRenderer\Animation\Easing::evaluate(\Symfony\Component\HtmlRenderer\Animation\Easing::parse($curve), $progress), 0.000001);
    }

    public static function animationSamples(): array
    {
        return [
            'linear@0' => ['linear', 0, 0],
            'linear@0.1' => ['linear', 0.1, 0],
            'linear@0.10390525' => ['linear', 0.10390525, 0.00390525],
            'linear@0.10390725' => ['linear', 0.10390725, 0.00390725],
            'linear@0.131249' => ['linear', 0.131249, 0.031249],
            'linear@0.131251' => ['linear', 0.131251, 0.031251],
            'linear@0.5' => ['linear', 0.5, 0.4],
            'linear@0.6' => ['linear', 0.6, 0.5],
            'linear@1.1' => ['linear', 1.1, 1],
            'linear@1.2' => ['linear', 1.2, 1],
            'steps(3,end)@0' => ['steps(3,end)', 0, 0],
            'steps(3,end)@0.1' => ['steps(3,end)', 0.1, 0],
            'steps(3,end)@0.10390525' => ['steps(3,end)', 0.10390525, 0],
            'steps(3,end)@0.10390725' => ['steps(3,end)', 0.10390725, 0],
            'steps(3,end)@0.131249' => ['steps(3,end)', 0.131249, 0],
            'steps(3,end)@0.131251' => ['steps(3,end)', 0.131251, 0],
            'steps(3,end)@0.5' => ['steps(3,end)', 0.5, 0.333333],
            'steps(3,end)@0.6' => ['steps(3,end)', 0.6, 0.333333],
            'steps(3,end)@1.1' => ['steps(3,end)', 1.1, 1],
            'steps(3,end)@1.2' => ['steps(3,end)', 1.2, 1],
            'ease-in@0' => ['ease-in', 0, 0],
            'ease-in@0.1' => ['ease-in', 0.1, 0],
            'ease-in@0.10390525' => ['ease-in', 0.10390525, 2.86921e-05],
            'ease-in@0.10390725' => ['ease-in', 0.10390725, 2.87215e-05],
            'ease-in@0.131249' => ['ease-in', 0.131249, 0.00178274],
            'ease-in@0.131251' => ['ease-in', 0.131251, 0.00178296],
            'ease-in@0.5' => ['ease-in', 0.5, 0.214861],
            'ease-in@0.6' => ['ease-in', 0.6, 0.315357],
            'ease-in@1.1' => ['ease-in', 1.1, 1],
            'ease-in@1.2' => ['ease-in', 1.2, 1],
        ];
    }
}
