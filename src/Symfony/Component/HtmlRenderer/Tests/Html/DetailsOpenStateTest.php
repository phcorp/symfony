<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DetailsOpenStateTest extends TestCase
{
    public function testDetailsNativeOpenAttributeKeepsTheOriginalExpansionSequence()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>details:open{color:red}details:not(:open){color:blue}</style><details open><summary>Summary</summary><span>Body</span></details>', new RenderingContext(400, 200));
        $details = $session->getDocument()->querySelector('details');
        $body = $details->querySelector('span');
        $this->assertTrue($details->hasAttribute('open'));
        $this->assertSame('red', $session->render()->getComputedStyle($details)['color']);
        $this->assertNotEmpty($session->render()->getBounds($body));
        $details->removeAttribute('open');
        $this->assertFalse($details->hasAttribute('open'));
        $this->assertSame('blue', $session->render()->getComputedStyle($details)['color']);
        $this->assertSame([], $session->render()->getBounds($body));
        $details->setAttribute('open', '');
        $this->assertTrue($details->hasAttribute('open'));
        $this->assertSame('red', $session->render()->getComputedStyle($details)['color']);
        $this->assertNotEmpty($session->render()->getBounds($body));
    }
}
