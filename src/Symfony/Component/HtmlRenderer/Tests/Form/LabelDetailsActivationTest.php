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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LabelDetailsActivationTest extends TestCase
{
    public function testLabelActivationUsesTheInitialDetailsRelationship()
    {
        foreach (['none', 'move-text', 'move-details', 'remove-details', 'remove-label', 'prevent'] as $mutation) {
            $session = (new HtmlRenderer())->createSession('<label id="l" for="c"><details id="d" open><summary>S</summary><p id="p">text</p></details></label><input type="checkbox" id="c">', new RenderingContext(320, 160));
            $document = $session->getDocument();
            $origin = $document->getElementById('p');
            $details = $document->getElementById('d');
            $label = $document->getElementById('l');
            $clicks = 0;
            $session->on('click', static function ($event) use ($mutation, $document, $origin, $details, $label, &$clicks): void {
                ++$clicks;
                match ($mutation) {
                    'move-text' => $document->body->appendChild($origin),
                    'move-details' => $document->body->appendChild($details),
                    'remove-details' => $details->remove(),
                    'remove-label' => $label->remove(),
                    'prevent' => $event->preventDefault(),
                    default => null,
                };
            }, $origin);
            $session->activate($origin);
            $this->assertSame(1, $clicks, $mutation);
            $this->assertFalse($session->isChecked($document->getElementById('c')), $mutation);
        }
    }

    public function testMovingLabelTextIntoDetailsDoesNotChangeItsInitialActivation()
    {
        $session = (new HtmlRenderer())->createSession('<label for="c"><p id="p">text</p><details id="d" open><summary>S</summary></details></label><input type="checkbox" id="c">', new RenderingContext(320, 160));
        $document = $session->getDocument();
        $origin = $document->getElementById('p');
        $session->on('click', static function () use ($document, $origin): void { $document->getElementById('d')->appendChild($origin); }, $origin);
        $session->activate($origin);
        $this->assertTrue($session->isChecked($document->getElementById('c')));
    }

    public function testGeneratedSummaryInsideALabelTogglesOnlyItsDetails()
    {
        $session = (new HtmlRenderer())->createSession('<label for="c"><details id="d" open><p id="p">text</p></details></label><input type="checkbox" id="c">', new RenderingContext(320, 160));
        $document = $session->getDocument();
        $details = $document->getElementById('d');
        $session->activate($document->getElementById('p'));
        $this->assertFalse($session->isChecked($document->getElementById('c')));
        $this->assertTrue($details->hasAttribute('open'));
        $session->activate($details);
        $this->assertFalse($session->isChecked($document->getElementById('c')));
        $this->assertFalse($details->hasAttribute('open'));
        $this->assertSame($details, $session->getFocusedElement());
    }

    public function testDetailsWithAnExplicitSummaryDoesNotToggleFromItsBackground()
    {
        $session = (new HtmlRenderer())->createSession('<label for="c"><details id="d" open><summary>S</summary><p>text</p></details></label><input type="checkbox" id="c">', new RenderingContext(320, 160));
        $document = $session->getDocument();
        $details = $document->getElementById('d');
        $session->activate($details);
        $this->assertFalse($session->isChecked($document->getElementById('c')));
        $this->assertTrue($details->hasAttribute('open'));
    }

    public function testForeignDetailsNameDoesNotAcquireHtmlActivation()
    {
        $session = (new HtmlRenderer())->createSession('<label id="l" for="c"></label><input id="c" type="checkbox">', new RenderingContext(320, 160));
        $document = $session->getDocument();
        $details = $document->createElementNS('http://www.w3.org/2000/svg', 'details');
        $document->getElementById('l')->appendChild($details);
        $this->assertSame($details, $details->closest('details'));
        $session->activate($details);
        $this->assertTrue($session->isChecked($document->getElementById('c')));
        $this->assertFalse($details->hasAttribute('open'));
    }
}
