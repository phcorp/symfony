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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Event\FormSubmitEvent;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class ReadonlyInputDocumentTest extends TestCase
{
    public function testReadonlyKeepsAllOriginalInputBytesAndAllowsSubmission()
    {
        $view = (new HtmlBuilder())->build('<form><input id="field" name="field" value="abc" readonly></form>');
        $input = $view->getById('field');
        $session = $view->getSession();
        $tui = new Tui(null, new VirtualTerminal(40, 24));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->setFocus($view->getRoot());
            $session->focus($input);
            $tui->handleInput("\x1b[F");
            $tui->processRender();
            $changes = 0;
            $session->on('input', static function () use (&$changes): void { ++$changes; }, $input);
            $session->on('change', static function () use (&$changes): void { ++$changes; }, $input);
            foreach (['x', "\x7f", "\x1b[3~", "\x15", "\x0b", "\x17", "\x1b[200~pasted\x1b[201~"] as $data) {
                $tui->handleInput($data);
            }
            $tui->handleInput("\x1b[D");
            $this->assertSame('abc', $session->getValue($input));
            $this->assertSame(0, $changes);
            $this->assertTrue($input->hasAttribute('readonly'));
            $this->assertSame([2, 2], $session->getTextSelection($input));
            $submitted = null;
            $tui->addListener(static function (FormSubmitEvent $event) use (&$submitted): void { $submitted = $event->getValues(); });
            $tui->handleInput("\r");
            $this->assertSame(['field' => 'abc'], $submitted);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
