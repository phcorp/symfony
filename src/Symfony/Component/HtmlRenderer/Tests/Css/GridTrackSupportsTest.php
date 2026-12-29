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

final class GridTrackSupportsTest extends TestCase
{
    #[DataProvider('provideTracks')]
    public function testTemplateTrackSupportUsesValidatedSyntax(string $value, bool $expected)
    {
        foreach (['grid-template-columns', 'grid-template-rows'] as $property) {
            $this->assertSame($expected, new CssParser()->supports('('.$property.':'.$value.')'), $property.':'.$value);
        }
    }

    public static function provideTracks(): iterable
    {
        yield ['minmax(10ch, 1fr) auto 25%', true];
        yield ['', false];
        yield ['repeat(auto-fill,1fr 2fr)', false];
        yield ['repeat(auto-fill, 1fr 2fr)', false];
        yield ['repeat(2,repeat(2,10px))', false];
        yield ['repeat(auto-fill,minmax(0,1fr))', true];
        yield ['minmax(1fr,10px)', false];
        yield ['minmax(10px,)', false];
        yield ['subgrid', true];
        yield ['subgrid [a]', false];
        yield ['none', true];
        yield ['10px; color:red', false];
        yield ["10px\n20px", true];
        yield ['1fr 2fr', true];
        yield ['0fr 1fr', true];
        yield ['[edge] 4ch repeat(auto-fill,[cell] 8ch) [tail] 4ch', true];
        yield ['[a b] repeat(2,[c] minmax(2px,1fr)) [tail]', true];
        yield ['[] 10px', true];
        yield ['[auto] 10px', false];
        yield ['[span] 10px', false];
        yield ['[inherit] 10px', false];
        yield ['[svg|name] 10px', false];
        yield ['[a 10px', false];
        yield ['[a[b]] 10px', false];
        yield ['none 10px', false];
        yield ['subgrid 10px', false];
        yield ['repeat(0,10px)', false];
        yield ['repeat(2,)', false];
        yield ['repeat(2,10px)garbage', false];
        yield ['repeat(auto-fill,10px) repeat(auto-fit,10px)', false];
        yield ['repeat(auto-fill,10px) 1fr', false];
        yield ['repeat(auto-fit,minmax(auto,20px)) 10px', true];
        yield ['repeat(auto-fill,minmax(min-content,1fr))', false];
        yield ['repeat(auto-fill,fit-content(10px))', false];
        yield ['minmax(minmax(1px,2px),3px)', false];
        yield ['minmax(1px,fit-content(10px))', false];
        yield ['fit-content(10px)', true];
        yield ['fit-content(-1px)', false];
        yield ['calc(10px + 1ch) minmax(min(2px,4px),1fr)', true];
        yield ['-1px 1fr', false];
        yield ['-1fr 1fr', false];
        yield ['10', false];
        yield ["10px\0", false];
        yield [str_repeat('calc(', 64).'1px'.str_repeat(')', 64), true];
        yield [str_repeat('calc(', 65).'1px'.str_repeat(')', 65), false];
        yield ['repeat(1000,1px)', true];
        yield ['repeat(1001,1px)', false];
        yield ['repeat(1000,1px 1px)', false];
        yield [str_repeat('1px ', 1001), false];
        yield ['['.str_repeat('a', 65536).'] 1px', false];
    }

    #[DataProvider('provideControlConditions')]
    public function testControlBytesSurviveConditionalBoundaries(string $condition, bool $expected)
    {
        $this->assertSame($expected, new CssParser()->supports($condition));
    }

    public static function provideControlConditions(): iterable
    {
        $grid = '(grid-template-columns:10px)';
        $display = '(display:grid)';
        yield ["\0".$grid, false];
        yield [$grid."\0", false];
        yield ['not '."\0".$grid, true];
        yield ['not (grid-template-columns:10px'."\0".')', true];
        yield [$grid."\0".' and '.$display, false];
        yield [$grid.' and '."\0".$display, false];
        yield [$grid."\0".' or '.$display, false];
        yield [$grid.' or '."\0".$display, true];
        yield ['(grid-template-columns:10px'."\0".') or '.$display, true];
        yield [" \t".$grid."\n", true];
        yield ['(--x:")(") or (display:grid)', true];
        yield ['(--x:"'."\0".'") or (display:grid)', true];
    }

    public function testExplicitUnitlessPolicyIsRetained()
    {
        $this->assertFalse(new CssParser()->supports('(grid-template-columns:10 1fr)'));
        $this->assertTrue(new CssParser(null, null, false, true)->supports('(grid-template-columns:10 1fr)'));
    }

    public function testTheSupportedConditionActuallySelectsItsRule()
    {
        $session = new HtmlRenderer()->createSession(
            '<style>main{display:grid;width:100px;grid-template-columns:20px 1fr}'
            .'@supports(grid-template-columns:minmax(10ch,1fr) auto 25%){main{grid-template-columns:10px 1fr}}'
            .'@supports(grid-template-columns:repeat(2,repeat(2,10px))){main{width:1px}}</style><main>'
            .'<i id="first"></i><i id="second"></i></main>',
            new RenderingContext(200, 100, null, null, null, null, [], ''),
        );
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $this->assertSame([10.0, 90.0], [$result->getBounds($session->getDocument()->getElementById('first'))[0]->width, $result->getBounds($session->getDocument()->getElementById('second'))[0]->width]);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }
}
