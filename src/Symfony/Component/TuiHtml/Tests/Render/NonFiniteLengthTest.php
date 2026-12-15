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
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NonFiniteLengthTest extends TestCase
{
    public function testTerminalInfinityReachesTheExistingDeviceConstraint()
    {
        foreach ([\Symfony\Component\TuiHtml\Style\Density::Condensed, \Symfony\Component\TuiHtml\Style\Density::Regular] as $density) {
            foreach (['calc(infinity * 1ch)' => 80000.0, 'calc(-infinity * 1ch)' => -80000.0, 'calc(NaN * 1ch)' => 0.0, '999999999999ch' => 80000.0, '1e30px' => 80000.0] as $value => $expected) {
                $view = new HtmlBuilder()->build('<!doctype html><style>html,body{margin:0}#b{position:relative;left:16px;left:'.$value.';width:1ch;height:1lh}</style><div id="b"></div>');
                $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density))->render(new RenderContext(80, 12));
                $result = $view->getSession()->render();
                $this->assertSame($expected, $result->getBounds($view->getById('b'))[0]->x, $value.' '.$density->value);
            }
        }
    }
}
