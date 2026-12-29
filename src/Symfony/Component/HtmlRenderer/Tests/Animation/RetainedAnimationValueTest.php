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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Interpolation;
use Symfony\Component\HtmlRenderer\Css\CssParser;

final class RetainedAnimationValueTest extends TestCase
{
    public function testKeyframesAreBounded()
    {
        $parser = new CssParser();
        $parser->parse('@keyframes many { '.implode(', ', \array_map(static fn (int $i) => $i / 100 .'%', range(0, 9999))).' { color: red } } @keyframes merged { 50% { color: red } 50% { opacity: 0 } }');
        $keyframes = $parser->takeKeyframes();
        $this->assertCount(100, $keyframes['many'], 'One block cannot have more than 100 keyframes either.');
        $this->assertSame([[0.5, ['opacity' => '0', 'color' => 'red']]], $keyframes['merged'], 'The same offset merges.');
    }

    public function testVisibilityStaysVisibleWhileOneEndIs()
    {
        $this->assertSame('visible', Interpolation::between('visible', 'hidden', 0.9));
        $this->assertSame('visible', Interpolation::between('hidden', 'visible', 0.1));
        $this->assertSame('hidden', Interpolation::between('visible', 'hidden', 1.0));
    }

    public function testListsAndFunctionsAreInterpolatedPartByPart()
    {
        $this->assertSame('5ch 2lh', Interpolation::between('0 1lh', '10ch 3lh', 0.5), 'A 0 is a length of the other unit.');
        $this->assertSame('translate(2ch, -1lh)', Interpolation::between('translate(0ch, 0lh)', 'translate(4ch, -2lh)', 0.5));
        $this->assertSame('1px 1px 2px #800080', Interpolation::between('0 0 0 red', '2px 2px 4px blue', 0.5));
        $this->assertSame('calc(10px * 0.75 + 50% * 0.25)', Interpolation::between('10px', '50%', 0.25), 'Lengths of two units, through calc().');
        $this->assertSame('rotate(45deg)', Interpolation::between('rotate(0deg)', 'rotate(90deg)', 0.5));
        $this->assertSame('linear-gradient(#800080, white)', Interpolation::between('linear-gradient(red, white)', 'linear-gradient(blue, white)', 0.5));
        // Of other shapes, or numbers that cannot be added, or a string: halfway
        $this->assertSame('1ch 2ch', Interpolation::between('1ch', '1ch 2ch', 0.6));
        $this->assertSame('1s', Interpolation::between('2deg', '1s', 0.6));
        $this->assertSame('"a 1"', Interpolation::between('"a 1"', '"a 9"', 0.4));
        $this->assertSame('solid', Interpolation::between('solid', 'dashed', 0.4));
        $this->assertTrue(Interpolation::isInterpolable('0 0', '1ch 2ch'));
        $this->assertFalse(Interpolation::isInterpolable('solid', 'dashed'));
        $this->assertFalse(Interpolation::isInterpolable('var(--a) 1ch', 'var(--a) 2ch'));
        // animation-composition: add, part by part
        $this->assertSame('3ch 1lh', Interpolation::add('1ch 0', '2ch 1lh'));
        $this->assertSame('calc(1ch + 2px)', Interpolation::add('1ch', '2px'));
    }
}
