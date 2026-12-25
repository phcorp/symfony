<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Text;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Text\Autospace;

class AutospaceTest extends TestCase
{
    public function testSupportedKindsAndInvalidCombinations()
    {
        $this->assertSame(['alpha', 'numeric'], Autospace::parse('normal'));
        $this->assertSame(['alpha', 'numeric'], Autospace::parse('auto'));
        $this->assertSame([], Autospace::parse('no-autospace'));
        $this->assertSame(['alpha'], Autospace::parse('ideograph-alpha insert'));
        $this->assertSame(['numeric'], Autospace::parse('ideograph-numeric replace'));
        $this->assertSame([], Autospace::parse('punctuation'));
        foreach (['', 'insert', 'normal insert', 'ideograph-alpha ideograph-alpha', 'ideograph-alpha insert replace', 'unknown'] as $value) {
            $this->assertNull(Autospace::parse($value), $value);
        }
    }

    public function testIdeographicBoundariesExcludeFullWidthCharacters()
    {
        $this->assertSame('在 Symfony 8 中使用 TUI 组件', Autospace::apply('在Symfony 8中使用TUI组件', ['alpha', 'numeric']));
        $this->assertSame('只有数字 2026 年Latin', Autospace::apply('只有数字2026年Latin', ['numeric']));
        $this->assertSame('只有 Latin 字母2026年', Autospace::apply('只有Latin字母2026年', ['alpha']));
        $this->assertSame('漢Ａ１字', Autospace::apply('漢Ａ１字', ['alpha', 'numeric']));
        $this->assertSame('漢字', Autospace::apply('漢字', []));
    }

    public function testBoundaryProbeDoesNotChangeTheText()
    {
        $this->assertSame(' ', Autospace::apply('字A', ['alpha'], true));
        $this->assertSame(' ', Autospace::apply('8年', ['numeric'], true));
        $this->assertSame('', Autospace::apply('字 A', ['alpha'], true));
        $this->assertSame('', Autospace::apply('字A', ['numeric'], true));
    }
}
