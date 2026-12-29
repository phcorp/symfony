<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Result\PaintStepIndex;

final class PaintStepIndexTest extends TestCase
{
    /**
     * The painted order stands for the one that keeps the subtrees of some nodes only when it left none of them out.
     */
    #[DataProvider('provideKeptNodes')]
    public function testKeptOrderHoldsTheStepsOfTheNodes(string $content, \Closure $nodes)
    {
        $filler = str_repeat('<p>filler text</p>', 20);
        $session = (new HtmlRenderer())->createSession('<!doctype html><div style="height:60px;overflow:hidden">'.$filler.$content.'</div>', new RenderingContext(400, 300));
        $result = $session->render();
        $layout = $result->getLayout();
        $kept = $nodes($layout, $session->getDocument());

        $expected = new \SplObjectStorage();
        foreach ($kept as $node) {
            for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->parentNode) {
                $expected[$ancestor] = null;
            }
        }
        $steps = (new PaintStepIndex($layout, $result->getPaintedSteps(), new ComposedTree(), false))->keeping($kept);

        $this->assertSame(self::describe(PaintOrder::build($layout, true, $expected)), self::describe($steps));
    }

    public static function provideKeptNodes(): iterable
    {
        yield 'an element the painted order left out' => ['<p id="target">target</p>', static fn (Fragment $layout, \Dom\HTMLDocument $document) => [$document->getElementById('target')]];
        yield 'an element it painted' => ['<p id="target">target</p>', static fn (Fragment $layout, \Dom\HTMLDocument $document) => [$document->querySelector('p')]];
        // The text has no element that leads to the host
        yield 'text right in a shadow root' => ['<div id="host"><template shadowrootmode="open">Shadow text <span>span</span></template></div>', static function (Fragment $layout): array {
            for ($stack = [$layout]; $fragment = array_pop($stack);) {
                if ($fragment->node instanceof \Dom\Text && str_starts_with($fragment->node->data, 'Shadow')) {
                    return [$fragment->node];
                }
                array_push($stack, ...$fragment->children);
            }

            return [];
        }];
    }

    private static function describe(array $steps): array
    {
        return \array_map(static fn (array $step): string => $step['type'].'#'.spl_object_id($step['fragment']), $steps);
    }
}
