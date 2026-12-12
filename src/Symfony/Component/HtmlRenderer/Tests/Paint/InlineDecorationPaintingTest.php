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
        $backgrounds = array_values(array_filter($operations, static fn (array $op): bool => 'rectangle' === $op['type'] && 'red' === $op['color']));
        $borders = array_values(array_filter($operations, static fn (array $op): bool => 'border' === $op['type']));
        self::assertCount($count, $backgrounds);
        self::assertCount($count, $borders);
        foreach ($bounds as $index => $box) {
            foreach (['x', 'y', 'width', 'height'] as $coordinate) {
                self::assertSame($box->$coordinate, $backgrounds[$index][$coordinate]);
                self::assertSame($box->$coordinate, $borders[$index][$coordinate]);
            }
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $expected = 'clone' === $mode || \in_array($side, ['top', 'bottom'], true) || 'left' === $side && 0 === $index || 'right' === $side && $index === $count - 1 ? 1.0 : 0.0;
                self::assertSame($expected, $borders[$index]['sides'][$side]['thickness'] ?? $borders[$index]['thickness']);
            }
        }
        $repeated = new HtmlRenderer()->render($html, $context)->getDisplayList()->getOperations();
        self::assertSame($operations, $repeated);
        self::assertSame(json_encode($operations, \JSON_THROW_ON_ERROR), json_encode($repeated, \JSON_THROW_ON_ERROR));
    }

    public static function modes(): iterable
    {
        yield 'clone' => ['clone', 3];
        yield 'slice' => ['slice', 2];
    }
}
