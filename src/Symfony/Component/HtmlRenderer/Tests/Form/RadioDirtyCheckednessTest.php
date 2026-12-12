<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class RadioDirtyCheckednessTest extends TestCase
{
    #[DataProvider('provideAutomaticUnchecking')]
    public function testAutomaticallyUncheckedPeerKeepsItsDirtyCheckedness(string $action)
    {
        $session = new HtmlRenderer()->createSession('<form><input id="a" type="radio" name="g" checked><input id="b" type="radio" name="g"'.('setter' === $action ? '' : ' checked').'></form>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        if ('setter' === $action) {
            $session->setChecked($b, true);
        } elseif ('reset' === $action) {
            $session->reset($document->querySelector('form'));
        }
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $a->removeAttribute('checked');
        $session->render();
        $a->setAttribute('checked', 'again');
        $session->render();
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $this->assertTrue($a->hasAttribute('checked'));
    }

    public static function provideAutomaticUnchecking(): iterable
    {
        yield 'property setter' => ['setter'];
        yield 'source parser' => ['parser'];
        yield 'form reset' => ['reset'];
    }

    public function testResetWithOneDefaultCheckedRestoresCleanCheckedness()
    {
        $session = new HtmlRenderer()->createSession('<form><input id="a" type="radio" name="g" checked><input id="b" type="radio" name="g"></form>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->setChecked($b, true);
        $session->reset($document->querySelector('form'));
        $this->assertTrue($session->isChecked($a));
        $a->removeAttribute('checked');
        $session->render();
        $this->assertFalse($session->isChecked($a));
        $this->assertFalse($session->isChecked($b));
    }

    public function testNeverCheckedPeersRemainClean()
    {
        $session = new HtmlRenderer()->createSession('<input id="a" type="radio" name="g" checked><input id="b" type="radio" name="g">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->setChecked($a, true);
        $b->setAttribute('checked', '');
        $session->render();
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
    }

    #[DataProvider('provideCancelledDefaults')]
    public function testCancellationDoesNotRestoreCleanRadioCheckedness(bool $initialChecked)
    {
        $session = new HtmlRenderer()->createSession('<input type="radio" name="g"'.($initialChecked ? ' checked' : '').'>', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $session->on('click', static fn ($event) => $event->preventDefault(), $input);
        $session->activate($input);
        $this->assertSame($initialChecked, $session->isChecked($input));
        if ($initialChecked) {
            $input->removeAttribute('checked');
        } else {
            $input->setAttribute('checked', '');
        }
        $session->render();
        $this->assertSame($initialChecked, $session->isChecked($input));
    }

    public static function provideCancelledDefaults(): iterable
    {
        yield 'initially unchecked' => [false];
        yield 'initially checked' => [true];
    }

    public function testChangingAPreactivatedCheckboxToRadioKeepsDirtyCheckedness()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox" checked>', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $session->on('click', static fn () => $input->setAttribute('type', 'radio'), $input);
        $session->activate($input);
        $this->assertFalse($session->isChecked($input));
        $input->removeAttribute('checked');
        $session->render();
        $input->setAttribute('checked', 'again');
        $session->render();
        $this->assertFalse($session->isChecked($input));
    }
}
