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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class OriginStableParagraphTest extends TestCase
{
    #[DataProvider('origins')]
    public function testMovingAParagraphDoesNotChangeItsIntrinsicLineHeight(float $origin, bool $bottom)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>*{margin:0}p{font:16px/16px monospace}a{vertical-align:'.($bottom ? 'bottom' : 'baseline').'}</style><div style="height:'.$origin.'px"></div><p id="p">a <a id="a" href="https://example.org">link</a> b</p>', new RenderingContext(400, 200));
        $result = $session->render();
        self::assertSame($origin, $result->getBounds($session->getDocument()->getElementById('p'))[0]->y);
        self::assertSame(16.0, $result->getBounds($session->getDocument()->getElementById('p'))[0]->height);
        self::assertSame(16.0, $result->getBounds($session->getDocument()->getElementById('a'))[0]->height);
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                self::assertSame($origin, $operation['y']);
            }
        }
    }

    public static function origins(): iterable
    {
        foreach ([0.0, 0.1, 1.1, 19.2, 31.75, 1000.1, 1000000000.1] as $origin) {
            yield [$origin, false];
            yield [$origin, true];
        }
    }
}
