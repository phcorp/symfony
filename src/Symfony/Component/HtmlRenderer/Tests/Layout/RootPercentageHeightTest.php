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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

final class RootPercentageHeightTest extends TestCase
{
    public function testAnAnonymousRootPassesTheViewportHeightOn()
    {
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $fragment = $engine->layout(new Box(null, 'block', [], [new Box(null, 'block', ['height' => '50%'])]), 100, 100);

        $this->assertSame(50.0, $fragment->children[0]->bounds->height);
    }

    public function testARootOfAnAutomaticHeightKeepsThePercentageHeightsInItIndefinite()
    {
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $root = new Box(\Dom\HTMLDocument::createEmpty()->createElement('div'), 'block', [], [new Box(null, 'block', ['height' => '50%'])]);
        $fragment = $engine->layout($root, 100, 100);

        $this->assertSame(0.0, $fragment->children[0]->bounds->height);
    }
}
