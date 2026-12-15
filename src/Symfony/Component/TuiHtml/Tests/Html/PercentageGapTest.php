<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class PercentageGapTest extends TestCase
{
    public function testPercentageGapUsesTheSharedCoreLayout()
    {
        $view = new HtmlBuilder()->build('<style>div{display:flex;width:20ch;column-gap:10%}span{width:1ch;flex-shrink:0}</style><div><span id="a">A</span><span id="b">B</span></div>');
        $view->getRoot()->render(new RenderContext(40, 5));
        $result = $view->getSession()->render();
        $this->assertSame(0.0, $result->getBounds($view->getById('a'))[0]->x);
        $this->assertSame(24.0, $result->getBounds($view->getById('b'))[0]->x);
    }
}
