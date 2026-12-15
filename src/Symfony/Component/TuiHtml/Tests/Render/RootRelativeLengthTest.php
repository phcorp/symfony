<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class RootRelativeLengthTest extends TestCase
{
    public function testRootAndCharacterUnitsKeepTheExplicitTerminalCellPolicy()
    {
        $view = new HtmlBuilder()->build('<!doctype html><style>html,body{margin:0}html{font-size:20px;line-height:30px}#box{font-size:40px;width:calc(1rch + 2rex);height:2rlh}#vertical{height:calc(2ex + 2rch);width:1ch}</style><div id="box"></div><div id="vertical"></div>');
        $view->getRoot()->render(new RenderContext(40, 12));
        $result = $view->getSession()->render();
        $bounds = $result->getBounds($view->getById('box'))[0];
        $this->assertSame([24.0, 32.0], [$bounds->width, $bounds->height]);
        $vertical = $result->getBounds($view->getById('vertical'))[0];
        $this->assertSame([8.0, 32.0], [$vertical->width, $vertical->height]);
    }
}
