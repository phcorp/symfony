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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class UnitlessLengthPolicyTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTerminalCellLengthsAreAnExplicitDocumentPolicy(Density $density)
    {
        $view = new HtmlBuilder()->build('<!doctype html><style>html,body{margin:0}#box{width:20px;width:3;height:2;--supported:no}@supports(width:3){#box{--supported:yes}}</style><div id="box"></div>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density))->render(new RenderContext(40, 10));
        $result = $view->getSession()->render();
        $box = $view->getById('box');
        $this->assertTrue($view->getSession()->getContext()->allowUnitlessLengths);
        $this->assertSame('yes', $result->getComputedStyle($box)['--supported']);
        $this->assertSame([24.0, 32.0], [$result->getBounds($box)[0]->width, $result->getBounds($box)[0]->height]);
    }

    public static function densities(): iterable
    {
        yield [Density::Condensed];
        yield [Density::Regular];
    }
}
