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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedSemanticContainersTest extends TestCase
{
    #[DataProvider('provideViewports')]
    public function testOriginalAddressAndHeadingGroupKeepTheirSourceAndBlockLayout(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<address id="a"><p>Street</p></address><hgroup id="h"><h1>T</h1><p>Sub</p></hgroup>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $address = $document->getElementById('a');
        $group = $document->getElementById('h');
        $result = $session->render();
        $this->assertInstanceOf(\Dom\Element::class, $address);
        $this->assertSame('block', $result->getComputedStyle($address)['display']);
        $this->assertSame('block', $result->getComputedStyle($group)['display']);
        $this->assertSame(2, $group->childElementCount);
        $this->assertNotEmpty($result->getBounds($address));
        $this->assertNotEmpty($result->getBounds($group));
        $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text');
        foreach (['Street', 'T', 'Sub'] as $word) {
            $this->assertContains($word, $text);
        }
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideViewports(): iterable
    {
        foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $viewport.' @'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
