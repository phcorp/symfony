<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class NativeDialogStateTest extends TestCase
{
    public function testModalDocumentContentAppearsAndDisappearsWithItsNativeOpenState()
    {
        $view = new HtmlBuilder()->build('<p>Top</p><dialog id="dialog"><button>B</button> Dialog</dialog><p>After</p>');
        $dialog = $view->getById('dialog');
        $context = new RenderContext(40, 16);
        self::assertStringNotContainsString('Dialog', implode("\n", $view->getRoot()->render($context)));
        $view->getSession()->showModal($dialog);
        self::assertStringContainsString('Dialog', implode("\n", $view->getRoot()->render($context)));
        self::assertNotEmpty($view->getSession()->render()->getBounds($dialog));
        $view->getSession()->close($dialog);
        self::assertStringNotContainsString('Dialog', implode("\n", $view->getRoot()->render($context)));
        self::assertSame([], $view->getSession()->render()->getBounds($dialog));
    }
}
