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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class HtmlBuilderClippedContentTest extends TestCase
{
    public function testAButtonDoesNotPaintVisuallyClippedOrHiddenChildren()
    {
        $view = (new HtmlBuilder())->build('<style>.sr-only { position: absolute; clip: rect(0, 0, 0, 0) }</style><button><span class="sr-only">Close</span> × <span hidden>never</span></button>');
        $output = AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(20, 4))));
        $this->assertStringNotContainsString('Close', $output);
        $this->assertStringNotContainsString('never', $output);
        $this->assertStringContainsString('×', $output);
        $this->assertSame('Close', $view->querySelector('.sr-only')->textContent);
    }
}
