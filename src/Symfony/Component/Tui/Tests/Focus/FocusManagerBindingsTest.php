<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Focus;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;

final class FocusManagerBindingsTest extends TestCase
{
    #[DataProvider('provideBindings')]
    public function testResolvedBindingsMatchTheNativeFocusActions(?array $overrides, string $next, string $previous)
    {
        $parser = new KeyParser();
        $bindings = new Keybindings($overrides ?? [], $parser);
        $tui = new Tui(null, new VirtualTerminal(40, 10), $bindings);
        $one = new InputWidget();
        $two = new InputWidget();
        $tui->add($one);
        $tui->add($two);
        $manager = $tui->getFocusManager();
        $resolved = $manager->getKeybindings();
        $this->assertSame($parser, $resolved->getParser());
        $this->assertTrue($resolved->matches($next, 'focus_next'));
        $this->assertTrue($manager->handleInput($next));
        $this->assertSame($two, $tui->getFocus());
        $this->assertTrue($resolved->matches($previous, 'focus_previous'));
        $this->assertTrue($manager->handleInput($previous));
        $this->assertSame($one, $tui->getFocus());
        if (null !== $overrides) {
            $this->assertFalse($resolved->matches("\x1b[17~", 'focus_next'));
        }
    }

    public static function provideBindings(): iterable
    {
        yield 'default' => [null, "\x1b[17~", "\x1b[17;2~"];
        yield 'override' => [['focus_next' => ['ctrl+n'], 'focus_previous' => ['ctrl+p']], "\x0e", "\x10"];
    }
}
