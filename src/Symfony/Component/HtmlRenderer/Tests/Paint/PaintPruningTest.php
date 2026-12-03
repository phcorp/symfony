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
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class PaintPruningTest extends TestCase
{
    #[DataProvider('provideDocuments')]
    public function testLeavingOutClippedSubtreesPaintsTheSameOperations(string $body, float $scroll)
    {
        $pruned = self::render($body, '', $scroll);
        // An ellipsis on the root, where nothing overflows, keeps every step
        $kept = self::render($body, 'html{text-overflow:ellipsis}', $scroll);

        self::assertNotEmpty(self::pruned($pruned));
        self::assertSame([], self::pruned($kept));
        self::assertEquals($kept->getDisplayList()->getOperations(), $pruned->getDisplayList()->getOperations());
    }

    public static function provideDocuments(): iterable
    {
        $paragraphs = static fn (int $from, int $to): string => implode('', array_map(static fn (int $i): string => '<p>P '.$i.'</p>', range($from, $to)));

        yield 'paragraphs below the view' => [$paragraphs(1, 20), 0.0];
        // Glyphs reach past the boxes of the lines next to the view
        yield 'paragraphs on both sides of the view' => [$paragraphs(1, 20), 64.0];
        // The clip of the box after the paragraphs is pushed again after their steps
        yield 'a clipped box after paragraphs above the view' => [$paragraphs(1, 6).'<div class="h"><div>inside</div></div>'.$paragraphs(7, 9), 96.0];
        yield 'an outline outside the view' => [$paragraphs(1, 6).'<p><span style="outline:1px solid red">P 7</span></p>', 0.0];
        yield 'a clip inside paragraphs below the view' => [$paragraphs(1, 3).'<div class="h"><p>P 4</p></div>'.$paragraphs(5, 9), 0.0];
        // Only the subtree of an ellipsis keeps its steps
        yield 'an ellipsis above paragraphs below the view' => ['<p class="e">abcdefghijkl</p>'.$paragraphs(1, 20), 0.0];
        // The marker follows the step before the layer of the positioned text, which takes the place of the last paragraphs
        yield 'an ellipsis marker after paragraphs below the view' => ['<p class="e">abc<span style="position:relative">defghijkl</span></p>'.$paragraphs(1, 20), 0.0];
    }

    private static function pruned(RenderingResult $result): array
    {
        return array_filter(PaintOrder::build($result->getLayout(), true), static fn (array $step): bool => 'pruned' === $step['type']);
    }

    private static function render(string $body, string $style, float $scroll): RenderingResult
    {
        $html = '<!doctype html><style>body{margin:0}#s{height:32px;overflow:hidden}p{margin:0}.h{overflow:hidden;height:16px}.e{width:40px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}'.$style.'</style><div id="s">'.$body.'</div>';
        $session = (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString($html), new RenderingContext(200, 100));
        $session->render();
        $session->scroll($session->getDocument()->getElementById('s'), 0, $scroll);

        return $session->render();
    }
}
