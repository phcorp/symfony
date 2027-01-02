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

final class GapSupportsTest extends TestCase
{
    #[DataProvider('provideGaps')]
    public function testGapSupportsUsesTheExplicitLengthProfile(string $property, string $value, bool $unitless, bool $expected)
    {
        $this->assertSame($expected, new CssParser(null, null, false, $unitless)->supports('('.$property.':'.$value.')'));
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#p{color:red}@supports('.$property.':'.$value.'){#p{color:lime}}</style><p id="p">X</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100, null, null, null, null, [], '', [], null, null, null, $unitless));
        $this->assertSame($expected ? 'lime' : 'red', $result->getComputedStyle($document->getElementById('p'))['color']);
        $this->assertContains($expected ? '#00ff00' : '#ff0000', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'color'));
    }

    public static function provideGaps(): iterable
    {
        foreach (['gap', 'row-gap', 'column-gap'] as $property) {
            yield [$property, 'calc(1 + 1)', true, true];
            yield [$property, 'calc(1 + 1)', false, false];
            yield [$property, '5%', false, true];
            yield [$property, '-1px', false, false];
            yield [$property, 'nope', true, false];
        }
    }
}
