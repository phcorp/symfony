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
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\SelectListWidget;

final class RetainedElementStyleCombinationTest extends TestCase
{
    public function testSelectedBoldAndFocusedUnderlineRemainIndependentFromTheWidgetColor()
    {
        $list = new SelectListWidget([]);
        $list->addStyleClass('menu');
        $sheet = new StyleSheet([
            '.menu' => new Style()->withColor('red'),
            SelectListWidget::class.'::selected' => new Style()->withBold(),
            '.menu::selected:focus' => new Style()->withUnderline(),
        ]);
        $selected = $sheet->resolveElement($list, 'selected');
        self::assertTrue($selected->getBold());
        self::assertNull($selected->getUnderline());
        self::assertSame(Color::named('red')->toForegroundCode(), $sheet->resolve($list)->getColor()->toForegroundCode());
        $list->setFocused(true);
        $selected = $sheet->resolveElement($list, 'selected');
        self::assertTrue($selected->getBold());
        self::assertTrue($selected->getUnderline());
        self::assertSame(Color::named('red')->toForegroundCode(), $sheet->resolve($list)->getColor()->toForegroundCode());
        $empty = $sheet->resolveElement($list, 'scroll-info');
        self::assertNull($empty->getBold());
        self::assertNull($empty->getUnderline());
        self::assertNull($empty->getColor());
    }

    public function testNativeBaseAndPartRulesKeepTheirValuesWhileInstanceStyleWins()
    {
        $list = new SelectListWidget([]);
        $sheet = new StyleSheet([
            SelectListWidget::class => new Style()->withBold()->withColor('red'),
            SelectListWidget::class.'::selected' => new Style()->withItalic()->withColor('blue'),
        ]);
        $resolved = $sheet->resolve($list);
        self::assertTrue($resolved->getBold());
        self::assertSame(Color::named('red')->toForegroundCode(), $resolved->getColor()->toForegroundCode());
        $selected = $sheet->resolveElement($list, 'selected');
        self::assertTrue($selected->getItalic());
        self::assertSame(Color::named('blue')->toForegroundCode(), $selected->getColor()->toForegroundCode());
        $list->setStyle(new Style()->withColor('green'));
        self::assertSame(Color::named('green')->toForegroundCode(), $sheet->resolve($list)->getColor()->toForegroundCode());
    }
}
