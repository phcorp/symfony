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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/**
 * The dictionary that breaks the scripts written without spaces looks at a bounded context around a boundary between
 * inline boxes, whatever the length of the texts on both sides.
 */
#[RequiresPhpExtension('intl')]
final class DictionaryLineBreakTest extends TestCase
{
    public function testTheContextAroundABoundaryIsBounded()
    {
        $run = str_repeat('ภาษาไทย', 3000);

        $this->assertTrue(LineBreaks::dictionaryBreak($run, 'เป็นภาษา'));
        $this->assertFalse(LineBreaks::dictionaryBreak($run.'ภา', 'ษาไทย'));
        $this->assertSame(LineBreaks::dictionaryBreak('ภาษาไทยภา', 'ษาไทย'), LineBreaks::dictionaryBreak($run.'ภา', 'ษาไทย'.$run));
    }
}
