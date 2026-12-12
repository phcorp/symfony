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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

#[RequiresPhpExtension('pcntl')]
final class FloatBottomRoundingTest extends TestCase
{
    /**
     * 33.2 + (191.28 - 33.2) is 191.27999999999997: content moved down to the bottom of the float is still beside it.
     */
    #[DataProvider('provideContentBelowAFloat')]
    public function testContentMovedBelowAFloatGoesPastItsBottomDespiteRounding(string $content, float $y)
    {
        pcntl_async_signals(true);
        pcntl_signal(\SIGALRM, static function (): never {
            throw new \RuntimeException('The layout did not finish within 10 seconds.');
        });
        pcntl_alarm(10);
        try {
            $result = new HtmlRenderer()->render('<!doctype html><body style="margin:0"><div style="width:300px;padding-top:33.2px"><div style="height:38.4px"></div><div style="float:right;width:300px;height:119.68px"></div>'.$content.'</div>', new RenderingContext(800, 600));
        } finally {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
        }

        self::assertEqualsWithDelta($y, $result->getBounds($result->getDocument()->getElementById('i'))[0]->y, 0.01);
    }

    public static function provideContentBelowAFloat(): iterable
    {
        yield 'replaced element' => ['<img id="i" width="6" height="6">', 191.28];
        yield 'inline block' => ['<span id="i" style="display:inline-block;width:10px;height:5px"></span>', 200.68];
        yield 'block formatting context' => ['<div id="i" style="display:flow-root;width:10px;height:5px"></div>', 191.28];
    }
}
