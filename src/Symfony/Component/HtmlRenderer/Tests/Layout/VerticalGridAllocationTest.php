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

final class VerticalGridAllocationTest extends TestCase
{
    #[DataProvider('provideForcedParents')]
    public function testForcedAutoWidthOwnersKeepTheirAllocatedWidth(string $parent)
    {
        $html = '<!doctype html><style>html,body{margin:0}</style><div style="'.$parent.'"><div id="grid" style="display:grid;writing-mode:vertical-rl;height:50px;flex:1;grid-template-columns:3px 4px;grid-template-rows:40px 1fr;gap:1px 2px"><i></i><i></i><i></i><i></i></div></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $grid = $session->getDocument()->querySelector('#grid');
        $result = $session->render();
        $this->assertSame('auto', $result->getComputedStyle($grid)['width'] ?? 'auto');
        $this->assertSame(200.0, $result->getBounds($grid)[0]->width);
    }

    public static function provideForcedParents(): iterable
    {
        yield 'flex' => ['display:flex;width:200px'];
        yield 'grid' => ['display:grid;width:200px;grid-template-columns:200px'];
    }
}
