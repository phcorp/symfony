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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class AnimatedOwnerRecordsTest extends TestCase
{
    #[DataProvider('provideAnimatedProperties')]
    public function testComputedAndResolvedValuesRemainDistinctForEachOwner(string $target, string $property)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><section><p data-owner="first">First</p><p data-owner="second">Second</p></section>');
        $source = $document->saveHtml();
        [$first, $second] = iterator_to_array($document->querySelectorAll('p'));
        $parser = new CssParser();
        $rules = $parser->parse('@keyframes phase{from{'.$property.':1px}to{'.$property.':3px}}'.$target.'{animation:phase 1s linear both}p{'.$property.':var(--owner)!important}p[data-owner="first"]{--owner:20px}p[data-owner="second"]{--owner:30px}');
        $bundle = new ParsedStylesheet($rules, $parser->takeRegisteredProperties(), $parser->takeKeyframes(), $parser->takeCounterStyles(), $parser->takeFunctions(), $parser->takePositionTries());
        $resolver = new StyleResolver();
        $timeline = new Timeline();
        foreach ([0.0, .5, 1.0] as $time) {
            $styles = $resolver->resolve($document, 400, 300, [], $timeline, $time, null, $bundle);
            $this->assertSame('20px', $styles[$first][$property]);
            $this->assertSame('30px', $styles[$second][$property]);
            foreach ([[$first, '20px'], [$second, '30px']] as [$owner, $expected]) {
                $record = $resolver->getCascadeRecord($owner);
                $this->assertSame($expected, $record['computed'][$property]);
                $this->assertSame($expected, $record['resolved'][$property]);
                $this->assertSame('var(--owner)', $record['declarations'][$property]['value']);
                $this->assertTrue($record['declarations'][$property]['important']);
            }
            $this->assertSame($source, $document->saveHtml());
        }
    }

    public static function provideAnimatedProperties(): iterable
    {
        yield 'inherited animation on undeclared owners' => ['section', 'letter-spacing'];
        yield 'animation declared on each owner' => ['p', 'padding-left'];
    }
}
