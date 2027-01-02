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

final class InlineDecorationPaintingTest extends TestCase
{
    #[DataProvider('modes')]
    public function testEachFragmentPaintsItsOwnBackgroundAndOnlyItsUncutBorders(string $mode, int $count)
    {
        $html = '<style>html,body{margin:0;padding:0;font:16px/16px monospace}p{margin:0;width:21ch}span{border:1px solid blue;padding:0 1ch;background:red;box-decoration-break:'.$mode.'}</style><p>Say <span id="span">one two three four five six seven</span> now.</p>';
        $context = new RenderingContext(400, 200);
        $session = new HtmlRenderer()->createSession($html, $context);
        $result = $session->render();
        $bounds = $result->getBounds($session->getDocument()->getElementById('span'));
        $operations = $result->getDisplayList()->getOperations();
        $backgrounds = array_values(array_filter($operations, static fn (array $op): bool => 'rectangle' === $op['type'] && '#ff0000' === $op['color']));
        $borders = array_values(array_filter($operations, static fn (array $op): bool => 'border' === $op['type']));
        $this->assertCount($count, $backgrounds);
        $this->assertCount($count, $borders);
        foreach ($bounds as $index => $box) {
            foreach (['x', 'y', 'width', 'height'] as $coordinate) {
                $this->assertSame($box->$coordinate, $backgrounds[$index][$coordinate]);
                $this->assertSame($box->$coordinate, $borders[$index][$coordinate]);
            }
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $expected = 'clone' === $mode || \in_array($side, ['top', 'bottom'], true) || 'left' === $side && 0 === $index || 'right' === $side && $index === $count - 1 ? 1.0 : 0.0;
                $this->assertSame($expected, $borders[$index]['sides'][$side]['thickness'] ?? $borders[$index]['thickness']);
            }
        }
        $repeated = new HtmlRenderer()->render($html, $context)->getDisplayList()->getOperations();
        $this->assertSame($operations, $repeated);
        $this->assertSame(json_encode($operations, \JSON_THROW_ON_ERROR), json_encode($repeated, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('decorationBreaks')]
    public function testABackgroundImageOfASlicedBoxIsPositionedOverItsFragmentsLaidEndToEnd(string $mode)
    {
        $html = '<style>html,body{margin:0;padding:0;font:16px/16px monospace}p{margin:0;width:21ch}span{padding:0 1ch;background:linear-gradient(red,blue) right center/1ch 1ch no-repeat;box-decoration-break:'.$mode.'}</style><p>Say <span>one two three four five six seven</span> now.</p>';
        $operations = new HtmlRenderer()->render($html, new RenderingContext(400, 200))->getDisplayList()->getOperations();
        $gradients = array_values(array_filter($operations, static fn (array $op): bool => 'gradient' === $op['type']));
        $this->assertGreaterThan(1, $count = \count($gradients));
        foreach ($gradients as $index => $gradient) {
            $start = $gradient['pattern']['x']['start'];
            if ('clone' === $mode || $index === $count - 1) {
                // At the right of the box, which only the last fragment of a sliced box shows
                $this->assertEqualsWithDelta($gradient['width'] - $gradient['pattern']['x']['size'], $start, 1e-9);
            } else {
                $this->assertGreaterThanOrEqual($gradient['width'], $start);
            }
        }
    }

    #[DataProvider('decorationBreaks')]
    public function testABackgroundImageWithoutPaddingOrBordersIsCutAtLines(string $mode)
    {
        $html = '<style>html,body{margin:0;padding:0;font:16px/16px monospace}p{margin:0;width:21ch}span{background-image:linear-gradient(90deg,red,blue);box-decoration-break:'.$mode.'}</style><p>Say <span id="span">one two three four five six seven</span> now.</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(400, 200));
        $result = $session->render();
        $bounds = $result->getBounds($session->getDocument()->getElementById('span'));
        $gradients = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'gradient' === $op['type']));
        $this->assertGreaterThan(1, $count = \count($bounds));
        $this->assertCount($count, $gradients);
        $total = array_sum(\array_map(static fn ($box): float => $box->width, $bounds));
        $offset = 0.0;
        foreach ($gradients as $index => $gradient) {
            $this->assertSame($bounds[$index]->x, $gradient['x']);
            $this->assertSame($bounds[$index]->width, $gradient['width']);
            // Sliced, the image spans the fragments laid end to end; cloned, each fragment lays out its own
            $this->assertEqualsWithDelta('clone' === $mode ? 0.0 : -$offset, $gradient['pattern']['x']['start'], 1e-9);
            $this->assertEqualsWithDelta('clone' === $mode ? $bounds[$index]->width : $total, $gradient['pattern']['x']['size'], 1e-9);
            $offset += $bounds[$index]->width;
        }
    }

    public static function decorationBreaks(): iterable
    {
        yield 'clone' => ['clone'];
        yield 'slice' => ['slice'];
    }

    public static function modes(): iterable
    {
        yield 'clone' => ['clone', 3];
        yield 'slice' => ['slice', 2];
    }
}
