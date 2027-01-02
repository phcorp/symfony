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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutBudget;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class InlineSplitGrowthTest extends TestCase
{
    /**
     * The line of each inline box splits the box in it at its texts again, which splits the boxes in that one: a box that
     * cannot be split, deep in nested boxes with texts, is found so once in a pass, and the texts of the boxes around it
     * count once against the inline fragments, not once for each box around them.
     */
    public function testTheBoxesAroundABoxThatCannotBeSplitAreSplitOnce()
    {
        $used = [];
        foreach ([50, 100] as $depth) {
            [$box, $text, $elements] = self::box($depth);
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $engine->layout($box, 400, 200);
            $budget = new LayoutBudget();
            $budget->reset($text, $elements);
            $used[] = $budget->inlineFragments - new \ReflectionProperty(LayoutEngine::class, 'budget')->getValue($engine)->inlineFragments;
        }

        $this->assertGreaterThan(0, $used[0]);
        $this->assertLessThan(2.2 * $used[0], $used[1], json_encode($used));
    }

    /**
     * @return array{Box, int, int}
     */
    private static function box(int $depth): array
    {
        $html = '<!doctype html><style>body{margin:0;font:16px/16px monospace}em{position:sticky}</style><body><p style="width:160px">aa <i style="border:1px solid">bb ';
        for ($i = 0; $i < $depth; ++$i) {
            $html .= '<span>t'.$i.' ';
        }
        $html .= '<em>word more</em>'.str_repeat(' x</span>', $depth).' cc</i></p>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);
        $box = new BoxBuilder($resolver->resolve($document, 400, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);

        return [$box, \strlen($document->documentElement->textContent), $document->getElementsByTagName('*')->length];
    }
}
