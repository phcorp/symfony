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

final class TypedTransitionTest extends TestCase
{
    #[DataProvider('discreteSamples')]
    public function testBrowserDiscretePropertySamples(string $property, string $from, string $to, float $time, string $expected)
    {
        $transition = 'transition:'.$property.' 1s linear allow-discrete';
        $session = (new HtmlRenderer())->createSession('<!doctype html><html style="margin:0"><body style="margin:0"><p style="margin:0;'.$property.':'.$from.';'.$transition.'">Text</p></body></html>', new RenderingContext(160, 160));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $p->setAttribute('style', 'margin:0;'.$property.':'.$to.';'.$transition);
        $session->render();
        $session->advance($time);
        $result = $session->render();
        $this->assertSame($expected, $result->getComputedStyle($p)[$property]);
    }

    public function testOrdinaryBackgroundImageTransitionDoesNotStart()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>Text</p>');
        $p = $document->querySelector('p');
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $values = ['background-image' => 'linear-gradient(red,red)', 'transition' => 'background-image 1s linear'];
        $timeline->apply($p, $values, [], 0);
        $values['background-image'] = 'linear-gradient(blue,blue)';
        $this->assertSame($values['background-image'], $timeline->apply($p, $values, [], 1)['background-image']);
        $this->assertFalse($timeline->hasPendingFrames(1));
        foreach (['url(a.png)', 'none', 'image-set(url(a.png) 1x)', 'linear-gradient(red,blue)'] as $from) {
            $this->assertSame($from, \Symfony\Component\HtmlRenderer\Animation\Interpolation::between($from, 'url(b.png)', .499999, 'background-image'));
            $this->assertSame('url(b.png)', \Symfony\Component\HtmlRenderer\Animation\Interpolation::between($from, 'url(b.png)', .5, 'background-image'));
            $this->assertFalse(\Symfony\Component\HtmlRenderer\Animation\Interpolation::isInterpolable($from, 'url(b.png)', 'background-image'));
        }
        $this->assertSame('linear-gradient(#800080,#800080)', \Symfony\Component\HtmlRenderer\Animation\Interpolation::between('linear-gradient(red,red)', 'linear-gradient(blue,blue)', .5));
    }

    public function testAnimationUsesPropertyTypesWithoutTerminalPaletteOrProgressQuantization()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes sample{from{opacity:0;color:rgb(0,0,0);background-image:linear-gradient(red,red)}to{opacity:1;color:rgb(200,0,0);background-image:linear-gradient(blue,blue)}}p{animation:sample 1s linear both}</style><p>Text</p>', new RenderingContext(160, 160));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $session->advance(.25);
        $values = $session->render()->getComputedStyle($p);
        $this->assertSame('0.25', $values['opacity']);
        $this->assertSame('#320000', $values['color']);
        $this->assertSame('linear-gradient(red,red)', $values['background-image']);
        $session->advance(.25);
        $this->assertSame('linear-gradient(blue,blue)', $session->render()->getComputedStyle($p)['background-image']);
    }

    public static function discreteSamples(): iterable
    {
        foreach ([0.0, .25, .499999, .5, .500001, .75, 1.0] as $time) {
            yield 'gradient@'.$time => ['background-image', 'linear-gradient(red,red)', 'linear-gradient(blue,blue)', $time, $time < .5 ? 'linear-gradient(red,red)' : 'linear-gradient(blue,blue)'];
            yield 'url@'.$time => ['background-image', 'url(data:image/png;base64,AA==)', 'none', $time, $time < .5 ? 'url(data:image/png;base64,AA==)' : 'none'];
            yield 'width@'.$time => ['width', 'auto', '100px', $time, $time < .5 ? 'auto' : '100px'];
            yield 'hide@'.$time => ['visibility', 'visible', 'hidden', $time, $time < 1 ? 'visible' : 'hidden'];
            yield 'show@'.$time => ['visibility', 'hidden', 'visible', $time, $time > 0 ? 'visible' : 'hidden'];
        }
    }
}
