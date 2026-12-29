<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class StyleRecordSharingTest extends TestCase
{
    public function testEqualComputedStylesRetainTheirDifferentDeclarationProvenance()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.a{color:red}#right{color:red}</style><p id="left" class="a">A</p><p id="right">B</p>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 320, 240);
        $left = $document->getElementById('left');
        $right = $document->getElementById('right');
        $this->assertSame($styles[$left], $styles[$right]);
        $left = $resolver->getCascadeRecord($left)['declarations']['color'];
        $right = $resolver->getCascadeRecord($right)['declarations']['color'];
        $this->assertNotSame($left['priority'], $right['priority']);
        $this->assertNotSame($left['order'], $right['order']);
    }

    public function testReturnedNestedRecordsRemainIndependentValues()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:red}p::before{content:"X";color:blue}::target-text{background-color:yellow}</style><p id="one">A</p><p id="two">B</p>');
        $html = $document->saveHtml();
        $resolver = new StyleResolver();
        $resolver->resolve($document, 320, 240);
        $one = $document->getElementById('one');
        $two = $document->getElementById('two');
        $copy = $resolver->getCascadeRecord($one);
        $copy['computed']['color'] = 'green';
        $copy['pseudos']['before']['computed']['color'] = 'lime';
        foreach ([$one, $two] as $element) {
            $this->assertSame('red', $resolver->getCascadeRecord($element)['computed']['color']);
            $this->assertSame('blue', $resolver->getPseudoStyle($element, 'before')['color']);
            $this->assertSame('yellow', $resolver->getPseudoStyle($element, 'target-text')['background-color']);
        }
        $this->assertSame($html, $document->saveHtml());
        $document->querySelector('style')->textContent = 'p{color:blue}';
        $resolver->resolve($document, 320, 240);
        $this->assertSame('blue', $resolver->getCascadeRecord($one)['computed']['color']);
        $this->assertSame('green', $copy['computed']['color']);
    }

    public function testEveryOwnerStillRunsCallbacksAndIndependentPseudoTransitions()
    {
        $calls = [];
        $value = static function (string $value, array $scope) use (&$calls): string {
            $calls[] = [$value, $scope];

            return str_contains($value, 'tone') ? 'red' : 'blue';
        };
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], '', [], null, $value);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:env(tone);background-color:env(background);opacity:1;transition:opacity 1s linear}p.changed{opacity:.25}p::before{content:"X";color:env(tone);opacity:1;transition:opacity 1s linear}p.changed::before{opacity:.5}</style><p id="one">A</p><p id="two">B</p><p>C</p>');
        $one = $document->getElementById('one');
        $two = $document->getElementById('two');
        $timeline = new Timeline();
        foreach ([0.0, 0.0, .5] as $index => $time) {
            if (1 === $index) {
                $one->setAttribute('class', 'changed');
            }
            $calls = [];
            $styles = $resolver->resolve($document, 320, 240, [], $timeline, $time);
            $this->assertCount(9, $calls);
            $this->assertSame('1', $styles[$two]['opacity']);
        }
        $this->assertSame('0.625', $styles[$one]['opacity']);
        $this->assertSame('0.75', $resolver->getPseudoStyle($one, 'before')['opacity']);
        $this->assertTrue($timeline->hasPendingFrames(.5));
    }
}
