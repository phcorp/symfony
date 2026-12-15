<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TableCellHeightTest extends TestCase
{
    public function testNestedCellsWithAHeightArePlacedOncePerLevel()
    {
        $content = new class implements ReplacedContentInterface {
            public int $layouts = 0;

            public function getIntrinsicSize(): IntrinsicSize
            {
                return new IntrinsicSize(10, 10, 1);
            }

            public function layout(float $width, float $availableHeight): ContentLayout
            {
                ++$this->layouts;

                return new ContentLayout(10, new DisplayList());
            }
        };
        $html = '<!doctype html><object id="leaf"></object>';
        for ($depth = 0; $depth < 20; ++$depth) {
            $html = '<table><tr><td style="height:'.(40 + $depth).'px;padding:1px">'.$html.'</td></tr></table>';
        }
        $context = new RenderingContext(400, 400, null, null, null, null, [], null, [], null, static fn (\Dom\Element $element): ?ReplacedContentInterface => 'leaf' === $element->id ? $content : null);
        $result = (new HtmlRenderer())->render($html, $context);

        $this->assertNotEmpty($result->getBounds($result->getDocument()->getElementById('leaf')));
        // Placing each cell once at its content height keeps the work linear in the depth, where placing it again
        // for its height would double it at each level
        $this->assertLessThanOrEqual(20, $content->layouts);
    }
}
