<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;
use Symfony\Component\HtmlRenderer\Css\RectClipParser;

final class RectClipParserTest extends TestCase
{
    public function testTheStructuralParserUsesTheExistingLengthValidator()
    {
        $seen = [];
        $length = static function (string $value) use (&$seen): bool {
            $seen[] = $value;

            return PropertySyntax::matches('<length>', $value);
        };
        $this->assertSame(['auto', 'calc(2px + 3px)', '4em', '0'], RectClipParser::parse('rect(AUTO, calc(2px + 3px), 4em, 0)', $length));
        $this->assertSame(['calc(2px + 3px)', '4em', '0'], $seen);
        $this->assertNull(RectClipParser::parse('rect(0,banana,0,0)', $length));
    }

    public function testOversizedInputAndAutoDoNotInvokeTheLengthCallback()
    {
        $calls = 0;
        $length = static function (string $value) use (&$calls): bool {
            ++$calls;

            return true;
        };
        $this->assertSame([], RectClipParser::parse(' AUTO ', $length));
        $this->assertNull(RectClipParser::parse('rect('.str_repeat(' ', 65536).'0,0,0,0)', $length));
        $this->assertSame(0, $calls);
    }
}
