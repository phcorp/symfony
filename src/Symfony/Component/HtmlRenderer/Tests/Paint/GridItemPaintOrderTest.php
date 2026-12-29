<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class GridItemPaintOrderTest extends TestCase
{
    #[DataProvider('provideContainers')]
    public function testAnItemIsPaintedOverTheOverflowOfThoseBeforeIt(string $container)
    {
        // Chrome paints each item whole, like an inline block: the border of the second over the text of the first
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="'.$container.'"><p style="margin:0;min-width:0;width:20px">aaaaaa</p><p style="margin:0;border-left:2px solid #ff0000">b</p></div><p style="margin:0">after</p>');
        $operations = (new HtmlRenderer())->render($document, new RenderingContext(400, 100, null, null, null, null, [], ''))->getDisplayList()->getOperations();
        $this->assertSame(['text aaaaaa', 'border', 'text b', 'text after'], \array_map(static fn (array $operation): string => trim($operation['type'].' '.($operation['text'] ?? '')), array_values(array_filter($operations, static fn (array $operation): bool => \in_array($operation['type'], ['text', 'border'], true)))));
    }

    public static function provideContainers(): iterable
    {
        yield 'grid' => ['display:grid;grid-template-columns:20px 20px'];
        yield 'flex' => ['display:flex'];
    }
}
