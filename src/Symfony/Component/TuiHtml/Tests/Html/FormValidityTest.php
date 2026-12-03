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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class FormValidityTest extends TestCase
{
    #[DataProvider('densities')]
    public function testFormsAndFieldsetsAreValidLikeTheirControls(Density $density)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<style>form:invalid button { opacity: 0.5 } fieldset:valid { color: #00ff00 }</style>
            <form id="form"><fieldset id="who"><input id="name" required aria-label="Name"></fieldset><fieldset id="extra"><input aria-label="Note"></fieldset><button id="send">Send</button></form>')->mount($tui);
        $view->getRoot()->setMediaContext(new MediaContext(40, 10)->withDensity($density))->setDensity($density);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $result = $session->render();
            self::assertSame('0.5', $result->getComputedStyle($view->getById('send'))['opacity']);
            self::assertSame($result->getComputedStyle($view->getById('form'))['color'], $result->getComputedStyle($view->getById('who'))['color']);
            self::assertSame('#00ff00', $result->getComputedStyle($view->getById('extra'))['color']);
            $name = $view->getById('name');
            self::assertInstanceOf(\Dom\HTMLElement::class, $name);
            self::assertSame('input', $name->localName);
            $session->setValue($name, 'Ada', true);
            $tui->requestRender();
            $tui->processRender();
            $result = $session->render();
            self::assertNull($result->getComputedStyle($view->getById('send'))['opacity'] ?? null);
            self::assertSame('#00ff00', $result->getComputedStyle($view->getById('who'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
