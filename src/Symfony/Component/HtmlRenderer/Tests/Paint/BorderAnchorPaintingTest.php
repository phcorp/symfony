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

final class BorderAnchorPaintingTest extends TestCase
{
    #[DataProvider('providePlacements')]
    public function testABorderOfUnequalSidesNamesTheRightEdgeThatPlacedItsBox(string $placement, ?string $anchor)
    {
        $html = '<!doctype html><style>body{margin:0}div{position:relative;width:100px;height:40px}i{display:block;width:0;height:0;border:4px solid transparent;border-top-color:red;'.$placement.'}</style><div><i></i></div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(200, 100));
        $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type']));

        $this->assertCount(1, $borders);
        $this->assertSame($anchor, $borders[0]['anchor'] ?? null);
    }

    public static function providePlacements(): iterable
    {
        yield 'by its right inset' => ['position:absolute;top:8px;right:8px', 'right'];
        yield 'fixed by its right inset' => ['position:fixed;right:0', 'right'];
        yield 'by its left inset' => ['position:absolute;left:8px', null];
        yield 'by both insets' => ['position:absolute;left:8px;right:8px', null];
        yield 'in the flow' => ['margin-left:16px', null];
        yield 'relative' => ['position:relative;right:8px', null];
    }
}
