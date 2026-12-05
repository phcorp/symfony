<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final class StyleSheetOverrideTest extends TestCase
{
    public function testOriginalNativeStylesheetOverrideIsStillCalled()
    {
        $sheet = new class extends StyleSheet {
            public function resolve(AbstractWidget $widget, ?int $columns = null): Style
            {
                return parent::resolve($widget, $columns)->withBold(40 === $columns);
            }
        };
        $renderer = new Renderer($sheet);
        $root = new ContainerWidget();
        $widget = new TextWidget('native');
        $root->add($widget);
        $renderer->renderFrame($root, 40, 5);
        self::assertTrue($renderer->resolveStyle($widget)->getBold());
    }
}
