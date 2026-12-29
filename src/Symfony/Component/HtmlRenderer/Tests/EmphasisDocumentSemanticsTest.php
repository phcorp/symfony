<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmphasisDocumentSemanticsTest extends TestCase
{
    public function testDecorationAndRubyLayoutDoNotMutateDocumentText()
    {
        $session = new HtmlRenderer()->createSession('<p id="p">Read <em style="text-emphasis: dot">this</em> <ruby>漢<rt>かん</rt></ruby></p>', new RenderingContext(390, 844));
        $document = $session->getDocument();
        $paragraph = $document->getElementById('p');
        $children = iterator_to_array($paragraph->childNodes);
        $source = $document->saveHtml();
        $this->assertSame('Read this 漢かん', $paragraph->textContent);
        $result = $session->render();
        $marks = array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '•' === $operation['text']);
        $this->assertCount(4, $marks);
        $this->assertSame('Read this 漢かん', $paragraph->textContent);
        $this->assertSame($children, iterator_to_array($paragraph->childNodes));
        $this->assertSame($source, $document->saveHtml());
        $session->setContext(new RenderingContext(1440, 900));
        $session->render();
        $this->assertSame('Read this 漢かん', $paragraph->textContent);
        $this->assertSame($children, iterator_to_array($paragraph->childNodes));
        $this->assertSame($source, $document->saveHtml());
    }
}
