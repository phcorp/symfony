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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

class DocumentUserAgentPolicyTest extends TestCase
{
    public function testNullAndEmptyKeepTheExistingTerminalPolicyAcrossResize()
    {
        foreach ([null, ''] as $policy) {
            $session = (new HtmlRenderer())->createSession('<h1 id="heading">Heading</h1><iframe id="frame" srcdoc="<body>Child</body>"></iframe>', new RenderingContext(320, 160, null, null, null, null, [], $policy));
            $widget = new DocumentWidget($session);
            $widget->render(new RenderContext(40, 10));
            $first = $session->getContext()->userAgentStylesheet;
            $this->assertStringContainsString('box-sizing: border-box', $first);
            $this->assertSame('16px', $session->render()->getComputedStyle($session->getDocument()->getElementById('heading'))['font-size']);
            $this->assertSame(0.0, $session->render()->getBounds($session->getDocument()->querySelector('body'))[0]->x);
            $child = $session->getEmbeddedSession($session->getDocument()->getElementById('frame'));
            $this->assertSame(0.0, $child->render()->getBounds($child->getDocument()->querySelector('body'))[0]->x);
            $widget->render(new RenderContext(50, 12));
            $this->assertSame($first, $session->getContext()->userAgentStylesheet);
        }
    }

    public function testCustomPolicyRemainsAuthoritative()
    {
        $policy = 'body{margin:3px}h1{font-size:13px}';
        $session = (new HtmlRenderer())->createSession('<h1 id="heading">Heading</h1>', new RenderingContext(320, 160, null, null, null, null, [], $policy));
        (new DocumentWidget($session))->render(new RenderContext(40, 10));
        $this->assertSame($policy, $session->getContext()->userAgentStylesheet);
        $this->assertSame('13px', $session->render()->getComputedStyle($session->getDocument()->getElementById('heading'))['font-size']);
    }

    public function testTheTerminalPolicyIsReadyBeforeTheFirstPointerLayout()
    {
        $context = new RenderingContext(160, 32);
        $session = (new HtmlRenderer())->createSession('<input id="input" style="width:80px;height:16px">', $context);
        $widget = new DocumentWidget($session);
        $this->assertStringContainsString('box-sizing: border-box', $session->getContext()->userAgentStylesheet);
        $this->assertSame($context->textMeasurer, $session->getContext()->textMeasurer);
        $this->assertSame($context->resourceLoader, $session->getContext()->resourceLoader);
        $this->assertSame($context->defaultFont, $session->getContext()->defaultFont);
        $this->assertSame($context->layoutMetrics, $session->getContext()->layoutMetrics);
        $widget->handlePointerAt(0, 0, true);
        $this->assertSame($session->getDocument()->getElementById('input'), $session->getFocusedElement());
    }

    public function testAnExplicitCustomContextKeepsItsIdentityAtConstruction()
    {
        $context = new RenderingContext(160, 32, null, null, null, null, [], 'body{margin:3px}');
        $session = (new HtmlRenderer())->createSession('<input>', $context);
        new DocumentWidget($session);
        $this->assertSame($context, $session->getContext());
    }
}
