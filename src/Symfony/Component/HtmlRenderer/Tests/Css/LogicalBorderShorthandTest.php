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

final class LogicalBorderShorthandTest extends TestCase
{
    #[DataProvider('provideBorders')]
    public function testLogicalShorthandsUseTheComputedWritingAxes(string $css, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="width:100px;height:50px;'.$css.'"></div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(300, 200, null, null, null, null, [], ''));
        $style = $result->getComputedStyle($document->getElementById('p'));
        foreach ($expected as $property => $value) {
            $this->assertSame($value, $style[$property] ?? null);
        }
        if (str_ends_with($css, 'initial')) {
            $this->assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type'])));
        }
    }

    public static function provideBorders(): iterable
    {
        yield ['border-block:1px double red', ['border-top-width' => '1px', 'border-bottom-style' => 'double', 'border-top-color' => 'red']];
        yield ['border-inline:1px solid;border-inline-end:none', ['border-left-style' => 'solid', 'border-right-style' => 'none']];
        yield ['direction:rtl;border-inline-start:2px solid blue', ['border-right-width' => '2px', 'border-right-color' => 'blue']];
        yield ['writing-mode:vertical-rl;border-block-start:2px solid red;border-inline-end:3px dotted blue', ['border-right-width' => '2px', 'border-bottom-width' => '3px', 'border-bottom-style' => 'dotted']];
        yield ['border-inline:1px solid red;border-left:3px dotted blue', ['border-left-width' => '3px', 'border-left-color' => 'blue']];
        yield ['border-left:3px dotted blue;border-inline:1px solid red', ['border-left-width' => '1px', 'border-left-color' => 'red']];
        yield ['--edge:2px solid blue;border-inline:var(--edge)', ['border-left-width' => '2px', 'border-right-color' => 'blue']];
        yield ['border-inline:1px solid red;border-inline:1px wavy', ['border-left-style' => 'solid', 'border-left-color' => 'red']];
        yield ['border-inline:1px solid red;border-inline:initial', ['border-left-style' => null, 'border-right-style' => null]];
        yield ['border-inline:solid', ['border-left-width' => 'medium', 'border-right-style' => 'solid']];
    }

    public function testOmittedLogicalComponentsKeepTheirCascadeProvenance()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="border-inline:solid"></div>');
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $resolver->resolve($document, 300, 200);
        $record = $resolver->getCascadeRecord($document->querySelector('div'));
        $this->assertTrue($record['declarations']['border-inline-start-width']['implicit']);
        $this->assertTrue($record['declarations']['border-inline-end-color']['implicit']);
        $this->assertFalse($record['declarations']['border-inline-start-style']['implicit']);
        $this->assertSame('border-inline', $record['declarations']['border-inline-start-width']['source']);
    }

    public function testSupportsUsesTheSharedBorderGrammar()
    {
        foreach (['border-inline', 'border-block', 'border-inline-start', 'border-inline-end', 'border-block-start', 'border-block-end'] as $property) {
            $this->assertTrue(new CssParser()->supports('('.$property.':1px solid currentcolor)'));
            $this->assertFalse(new CssParser()->supports('('.$property.':1px solid solid)'));
            $this->assertFalse(new CssParser()->supports('('.$property.':1 solid)'));
        }
    }
}
