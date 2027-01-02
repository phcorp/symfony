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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class CheckedStateEligibilityTest extends TestCase
{
    #[DataProvider('provideControls')]
    public function testCheckedPseudoOnlyAppliesToEligibleHtmlControls(string $html, bool $expected)
    {
        $session = new HtmlRenderer()->createSession('<style>:checked{color:red}</style>'.$html, new RenderingContext(320, 100));
        $input = $session->getDocument()->getElementById('s');
        $this->assertSame($expected, 'red' === $session->render()->getComputedStyle($input)['color']);
    }

    public static function provideControls(): iterable
    {
        yield 'checkbox' => ['<input id="s" type="checkbox" checked>', true];
        yield 'radio' => ['<input id="s" type="radio" checked>', true];
        yield 'text checked attribute' => ['<input id="s" checked>', false];
        yield 'checkbox selected attribute' => ['<input id="s" type="checkbox" selected>', false];
        yield 'button checked attribute' => ['<button id="s" checked>Button</button>', false];
        yield 'selected option' => ['<select><option>First</option><option id="s" selected>Second</option></select>', true];
        yield 'option checked attribute' => ['<select><option selected>First</option><option id="s" checked>Second</option></select>', false];
    }

    public function testChangingTypeRetainsCheckedPropertyWithoutMatchingCheckedPseudo()
    {
        foreach (['checkbox', 'radio'] as $type) {
            $session = new HtmlRenderer()->createSession('<style>input:checked{color:red}</style><input type="'.$type.'">', new RenderingContext(160, 64));
            $input = $session->getDocument()->querySelector('input');
            $session->on('click', static fn () => $input->setAttribute('type', 'text'), $input);
            $session->activate($input);
            $this->assertTrue($session->isChecked($input));
            $this->assertNotSame('red', $session->render()->getComputedStyle($input)['color']);
        }
    }

    public function testForeignNamespaceInputDoesNotAcquireHtmlCheckedSemantics()
    {
        $session = new HtmlRenderer()->createSession('<style>:checked{color:red}</style><svg></svg>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $input = $document->createElementNS('http://www.w3.org/2000/svg', 'input');
        $input->setAttribute('type', 'checkbox');
        $input->setAttribute('checked', '');
        $document->querySelector('svg')->append($input);
        $this->assertNotSame('red', $session->render()->getComputedStyle($input)['color']);
    }
}
