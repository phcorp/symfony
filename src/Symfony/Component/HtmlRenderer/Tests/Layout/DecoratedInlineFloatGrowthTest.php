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
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\PlacementMemo;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class DecoratedInlineFloatGrowthTest extends TestCase
{
    /**
     * Decorated inline boxes beside floats are cut for the floats beside their lines, which the parts they keep are
     * known by: a key as long whatever the number of floats, so that n boxes beside n floats keep n keys, not n² bytes.
     */
    public function testTheKeysOfTheCutsOfDecoratedBoxesBesideFloatsDoNotGrowWithTheFloats()
    {
        $bytes = [];
        foreach ([16, 32] as $count) {
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $engine->layout(self::box($count), 400, 200);
            $memo = new \ReflectionProperty(LayoutEngine::class, 'placementMemo')->getValue($engine);
            $keys = [];
            foreach (new \ReflectionProperty(PlacementMemo::class, 'decoratedParts')->getValue($memo) ?? [] as $known) {
                array_push($keys, ...array_keys($known));
            }
            $this->assertGreaterThanOrEqual($count, \count($keys));
            $bytes[] = array_sum(\array_map(\strlen(...), $keys)) / \count($keys);
        }

        $this->assertLessThan($bytes[0] + 16, $bytes[1], json_encode($bytes));
    }

    /**
     * Each box beside n floats reads them all: the reads count against the inline parts the layout may cut.
     */
    public function testTheFloatsBesideDecoratedBoxesCountAgainstTheLayoutBudget()
    {
        $left = [];
        foreach (['4000px', '0'] as $height) {
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $engine->layout(self::box(32, $height), 400, 200);
            $left[] = new \ReflectionProperty(LayoutEngine::class, 'budget')->getValue($engine)->inlineFragments;
        }

        $this->assertGreaterThanOrEqual(32 * 32, $left[1] - $left[0]);
    }

    private static function box(int $count, string $height = '4000px'): Box
    {
        $html = '<!doctype html><style>body{margin:0;font:16px/16px monospace}i{float:left;width:0;height:'.$height.'}b{padding:0 2px;border:1px solid}</style><body>'.str_repeat('<i></i>', $count);
        for ($i = 0; $i < $count; ++$i) {
            $html .= 'x <b>aa bb cc dd ee ff gg hh ii jj kk ll mm nn</b><br>';
        }
        $document = \Dom\HTMLDocument::createFromString($html);
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);

        return new BoxBuilder($resolver->resolve($document, 400, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);
    }
}
