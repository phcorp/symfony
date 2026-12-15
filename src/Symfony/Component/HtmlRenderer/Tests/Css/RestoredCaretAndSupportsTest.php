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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RestoredCaretAndSupportsTest extends TestCase
{
    #[DataProvider('provideCarets')]
    public function testCaretShorthandResolvesTheExistingLonghands(string $css, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="'.$css.'">X</div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100));
        $style = $result->getComputedStyle($document->getElementById('p'));
        foreach ($expected as $name => $value) {
            $this->assertSame($value, $style[$name] ?? null);
        }
    }

    public static function provideCarets(): iterable
    {
        yield ['caret:red manual bar', ['caret-color' => 'red', 'caret-animation' => 'manual', 'caret-shape' => 'bar']];
        yield ['caret:manual bar;caret-animation:auto', ['caret-animation' => 'auto', 'caret-shape' => 'bar']];
        yield ['caret:block', ['caret-shape' => 'block', 'caret-animation' => 'auto']];
        yield ['caret:lime manual bar', ['caret-color' => 'lime', 'caret-animation' => 'manual', 'caret-shape' => 'bar']];
        yield ['caret:red manual block;caret:auto', ['caret-color' => null, 'caret-animation' => 'auto', 'caret-shape' => 'auto']];
        yield ['--caret:red manual bar;caret:var(--caret)', ['caret-color' => 'red', 'caret-animation' => 'manual', 'caret-shape' => 'bar']];
        yield ['caret:red manual bar;caret:red blue', ['caret-color' => 'red', 'caret-animation' => 'manual', 'caret-shape' => 'bar']];
        yield ['caret:red manual bar;caret:bar block', ['caret-shape' => 'bar']];
    }

    #[DataProvider('provideSupports')]
    public function testImplementedGrammarDrivesSupportsAndTheCascade(string $property, string $value, bool $expected)
    {
        $this->assertSame($expected, new CssParser()->supports('('.$property.':'.$value.')'));
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#p{color:red}@supports('.$property.':'.$value.'){#p{color:lime}}</style><p id="p">X</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100));
        $this->assertSame($expected ? 'lime' : 'red', $result->getComputedStyle($document->getElementById('p'))['color']);
    }

    public static function provideSupports(): iterable
    {
        yield ['border', '1px solid currentcolor', true];
        yield ['border', 'solid solid', false];
        yield ['place-items', 'center stretch', true];
        yield ['place-items', 'potato stretch', false];
        yield ['background-position', 'center top', true];
        yield ['background-position', 'bottom 10% right', true];
        yield ['background-position', 'potato top', false];
        yield ['transform', 'translate(-50%, -50%)', true];
        yield ['transform', 'translate(potato)', false];
        yield ['flex-grow', '-1', false];
        yield ['flex-shrink', '-1', false];
        yield ['flex-grow', '2', true];
        yield ['unknown-feature', '1', false];
        yield ['caret', 'red manual bar', true];
        yield ['caret', 'bar block', false];
    }

    public function testInvalidNegativeFlexFactorPreservesThePriorDeclaration()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="flex-grow:2;flex-grow:-1;flex-shrink:3;flex-shrink:-1">X</div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100));
        $style = $result->getComputedStyle($document->getElementById('p'));
        $this->assertSame('2', $style['flex-grow']);
        $this->assertSame('3', $style['flex-shrink']);
    }
}
