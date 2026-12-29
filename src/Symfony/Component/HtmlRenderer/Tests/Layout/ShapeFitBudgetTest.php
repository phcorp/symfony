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

final class ShapeFitBudgetTest extends TestCase
{
    public function testExhaustedSearchFallsBackAndTheNextRootGetsAFreshBudget()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="float"></div><span id="atom"></span>');
        $owner = $document->getElementById('float');
        $atom = $document->getElementById('atom');
        $points = [];
        for ($i = 0; $i < 8190; ++$i) {
            $points[] = ['0 0', '100% 0', '0 100%'][$i % 3];
        }
        $root = new Box($document->documentElement, 'block', [], [new Box($owner, 'block', ['float' => 'left', 'width' => '96px', 'height' => '1000000000px', 'shape-outside' => 'polygon('.implode(',', $points).')', 'shape-margin' => '8px']), new Box($atom, 'inline-block', ['width' => '32px', 'height' => '16px', 'vertical-align' => 'top'])]);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $fragment = $engine->layout($root, 64, 300);
        $this->assertSame(1.0e9, $fragment->children[1]->bounds->y);
        $this->assertSame(-1, (new \ReflectionProperty($engine, 'budget'))->getValue($engine)->shapeFitWork);
        $this->assertSame($atom, $fragment->children[1]->node);
        $simple = new Box($document->documentElement, 'block', [], [new Box($owner, 'block', ['float' => 'left', 'width' => '96px', 'height' => '96px', 'shape-outside' => 'circle(50% at 0 0)']), new Box($atom, 'inline-block', ['width' => '32px', 'height' => '16px', 'vertical-align' => 'top'])]);
        $next = $engine->layout($simple, 64, 300);
        $this->assertSame(36.0, $next->children[1]->bounds->y);
        $this->assertSame($atom, $next->children[1]->node);
        $this->assertSame(1.0e9, $fragment->children[1]->bounds->y);
    }
}
