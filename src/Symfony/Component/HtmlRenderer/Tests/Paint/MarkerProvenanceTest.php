<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MarkerProvenanceTest extends TestCase
{
    public function testOnlyActualMarkerTextCarriesItsPseudoElement()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>li{direction:rtl}li::before{content:"B"}li::marker{content:"• "}</style><ul><li>body</li></ul><p>• </p>', new RenderingContext(320, 160));
        $source = $session->getDocument()->saveHtml();
        $ops = $session->render()->getDisplayList()->getOperations();
        $marked = array_values(array_filter($ops, static fn (array $op): bool => isset($op['pseudo-element'])));
        $this->assertCount(1, $marked);
        $this->assertSame('marker', $marked[0]['pseudo-element']);
        $this->assertSame('• ', $marked[0]['text']);
        $this->assertSame('rtl', $marked[0]['direction']);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }
}
