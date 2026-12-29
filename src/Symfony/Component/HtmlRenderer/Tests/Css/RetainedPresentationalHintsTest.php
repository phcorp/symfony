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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class RetainedPresentationalHintsTest extends TestCase
{
    public function testAttributesStandForDeclarations()
    {
        [$document, $resolver, $styles] = $this->resolve('', '<textarea id="t" cols="30"></textarea><p id="p" align="center">x</p><table id="table" width="50%" border="0" bgcolor="#112233"><tr><td id="td" nowrap align="right" width="80">a</td></tr></table>');
        $value = static fn (string $id, string $property) => $resolver->getCascadeRecord($document->getElementById($id))['cascaded'][$property] ?? null;
        $this->assertArrayNotHasKey('width', $resolver->getCascadeRecord($document->getElementById('t'))['cascaded']);
        $this->assertSame('-webkit-center', $value('p', 'text-align'));
        $this->assertSame('50%', $value('table', 'width'));
        $this->assertSame('none', $resolver->getCascadeRecord($document->getElementById('table'))['declarations']['border-top-style']['source-value']);
        $this->assertSame('#112233', $value('table', 'background-color'));
        $this->assertSame('nowrap', $value('td', 'white-space'));
        $this->assertSame('-webkit-right', $value('td', 'text-align'));
        $this->assertSame('80px', $value('td', 'width'));
    }

    public function testTheSizeAndTheFaceOfAFont()
    {
        [$document, $resolver, $styles] = $this->resolve('font { display: block }', '<font id="a" size="5" face="small, serif">a</font><font id="b" size="+2">b</font><font id="c" size="-9">c</font><font id="d" size="big" face="x;y">d</font>');
        $value = static fn (string $id, string $property) => $resolver->getCascadeRecord($document->getElementById($id))['cascaded'][$property] ?? null;
        $this->assertSame('x-large', $value('a', 'font-size'));
        $this->assertSame('small, serif', $value('a', 'font-family'));
        $this->assertSame('x-large', $value('b', 'font-size'), 'Relative to 3.');
        $this->assertSame('x-small', $value('c', 'font-size'), 'At least 1.');
        $this->assertNull($value('d', 'font-size'), 'Not a number.');
        $this->assertNull($value('d', 'font-family'), 'Only names.');
    }

    public function testAnyRuleWins()
    {
        [$document, $resolver, $styles] = $this->resolve('@layer base { p { text-align: left } } textarea { width: 10ch }', '<textarea id="t" cols="30"></textarea><p id="p" align="center">x</p>');
        $value = static fn (string $id, string $property) => $resolver->getCascadeRecord($document->getElementById($id))['cascaded'][$property] ?? null;
        $this->assertSame('10ch', $value('t', 'width'));
        $this->assertSame('left', $value('p', 'text-align'), 'Even in a layer.');
    }

    public function testOnlyValuesGoThrough()
    {
        [$document, $resolver, $styles] = $this->resolve('', '<table id="table" bgcolor="red; display: none"><tr><td>a</td></tr></table>');
        $this->assertNull($styles[$document->getElementById('table')]['background-color'] ?? null);
        $this->assertNotSame('none', $styles[$document->getElementById('table')]['display'] ?? null);
    }

    private function resolve(string $css, string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString('<style>'.$css.'</style>'.$html, \LIBXML_NOERROR);
        $resolver = new StyleResolver();

        return [$document, $resolver, $resolver->resolve($document, 640, 384)];
    }
}
