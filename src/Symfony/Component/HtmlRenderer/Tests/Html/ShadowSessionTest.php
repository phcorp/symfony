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
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ShadowSessionTest extends TestCase
{
    public function testSourceAndFragmentMutationsRetainStableOwnersAndInvalidateRendering()
    {
        $session = (new HtmlRenderer())->createSession('<style>user-card{display:block}</style><user-card><template shadowrootmode="open"><p id="inside">Inside</p></template><span>Unassigned</span></user-card>', new RenderingContext(400, 300));
        $first = $session->render();
        $inside = $this->textOwner($first, 'Inside');
        $this->assertNotNull($inside);
        $this->assertFalse($inside->isConnected);
        $this->assertSame($first, $session->render());
        $this->assertNull($session->getDocument()->getElementById('inside'));
        $session->getDocument()->body->appendChild($session->getDocument()->createElement('aside'));
        $second = $session->render();
        $this->assertNotSame($first, $second);
        $this->assertSame($inside, $this->textOwner($second, 'Inside'));
        $inside->textContent = 'Changed';
        $third = $session->render();
        $this->assertNotSame($second, $third);
        $this->assertSame($inside, $this->textOwner($third, 'Changed'));
        $this->assertSame($third, $session->render());
        $this->assertStringContainsString('Inside', $session->getDocument()->querySelector('template')->innerHTML);
        $session->getDocument()->querySelector('template')->innerHTML = '<p id="inside">Replacement</p>';
        $fourth = $session->render();
        $this->assertNotSame($inside, $this->textOwner($fourth, 'Replacement'));
        $this->assertSame([], $fourth->getBounds($inside));
    }

    public function testUnchangedFramesAndExplicitInvalidationDoNotReconstructTheView()
    {
        $session = (new HtmlRenderer())->createSession('<user-card><template shadowrootmode="open"><p>Inside</p></template></user-card>', new RenderingContext(400, 300));
        $first = $session->render();
        $composition = (new \ReflectionProperty($session, 'composition'))->getValue($session);
        $document = $composition->view()['document'];
        $this->assertSame($first, $session->render());
        $this->assertSame($document, $composition->view()['document']);
        $session->invalidate();
        $this->assertNotSame($first, $session->render());
        $this->assertSame($document, $composition->view()['document']);
    }

    public function testReplacingAViewReleasesItsConnectedSvgResourceEntries()
    {
        $session = (new HtmlRenderer())->createSession('<user-card><template shadowrootmode="open"><svg width="8" height="8"><rect width="8" height="8" fill="red"/></svg></template></user-card>', new RenderingContext(400, 300));
        $resources = (new \ReflectionProperty($session, 'resources'))->getValue($session);
        $views = new \ReflectionProperty($resources, 'svgViews');
        for ($index = 0; $index < 5; ++$index) {
            $session->getDocument()->body->setAttribute('data-revision', (string) $index);
            $result = $session->render();
            $this->assertContains('svg', array_column($result->getDisplayList()->getOperations(), 'type'));
            $this->assertCount(1, $views->getValue($resources));
        }
    }

    public function testRemovingTheLastRootReturnsToTheSourceDocumentFastPath()
    {
        $session = (new HtmlRenderer())->createSession('<user-card><template shadowrootmode="open"><p>Inside</p></template></user-card>', new RenderingContext(400, 300));
        $inside = $this->textOwner($session->render(), 'Inside');
        $session->getDocument()->querySelector('user-card')->remove();
        $result = $session->render();
        $this->assertSame([], $result->getBounds($inside));
        $composition = (new \ReflectionProperty($session, 'composition'))->getValue($session);
        $this->assertNull($composition->view());
        $this->assertNull($composition->roots());
        $this->assertSame($result, $session->render());
    }

    public function testMembershipRefreshCanRemoveTheLastShadowView()
    {
        $session = (new HtmlRenderer())->createSession('<user-card id="host"><template shadowrootmode="open"><p>Inside</p></template></user-card>', new RenderingContext(200, 100));
        $session->render();
        $document = $session->getDocument();
        $host = $document->getElementById('host');
        $host->remove();
        $button = $document->createElement('button');
        $button->textContent = 'New';
        $document->body->appendChild($button);
        $this->assertTrue($session->containsElement($button));
        $this->assertFalse($session->containsElement($host));
        $this->assertNotEmpty($session->render()->getBounds($button));
    }

    private function textOwner(RenderingResult $result, string $text): ?\Dom\Element
    {
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type'] && $text === $operation['text']) {
                return $result->getElementAt($operation['x'] + $operation['width'] / 2, $operation['y'] + $operation['height'] / 2);
            }
        }

        return null;
    }
}
