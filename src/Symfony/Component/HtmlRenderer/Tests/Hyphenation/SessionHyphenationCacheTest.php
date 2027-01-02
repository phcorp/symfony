<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Hyphenation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SessionHyphenationCacheTest extends TestCase
{
    public function testResizingAndReflowKeepWordAndLanguageMeasurements()
    {
        $provider = self::provider();
        $context = new RenderingContext(64, 128, null, null, null, null, [], '', [], $provider);
        $session = new HtmlRenderer()->createSession('<p lang="en" style="hyphens:auto">hyphenation hyphenation</p>', $context);
        foreach ([64, 160, 64] as $width) {
            $session->setContext($context->withViewport($width, 128));
            $session->render();
        }
        $this->assertSame([['hyphenation', 'en']], $provider->calls);
        $session->getDocument()->querySelector('p')->textContent = 'hyphenation Wonderful';
        $session->render();
        $this->assertSame([['hyphenation', 'en'], ['Wonderful', 'en']], $provider->calls);
    }

    public function testChangingProvidersInvalidatesTheDictionaryCacheWithoutChangingPublicContext()
    {
        $first = self::provider();
        $second = self::provider();
        $initial = new RenderingContext(64, 128, null, null, null, null, [], '', [], $first);
        $session = new HtmlRenderer()->createSession('<p lang="en" style="hyphens:auto">hyphenation</p>', $initial);
        $session->render();
        $this->assertSame($initial, $session->getContext());
        $this->assertSame($first, $session->getContext()->hyphenator);
        $replacement = new RenderingContext(64, 128, null, null, null, null, [], '', [], $second);
        $session->setContext($replacement);
        $session->render();
        $session->invalidate();
        $session->render();
        $this->assertSame([['hyphenation', 'en']], $first->calls);
        $this->assertSame([['hyphenation', 'en']], $second->calls);
        $this->assertSame($replacement, $session->getContext());
        $this->assertSame($second, $session->getContext()->hyphenator);
    }

    public function testDictionaryCachesBelongToTheirDocumentSession()
    {
        $provider = self::provider();
        $context = new RenderingContext(64, 128, null, null, null, null, [], '', [], $provider);
        $renderer = new HtmlRenderer();
        foreach ([1, 2] as $iteration) {
            $renderer->createSession('<p lang="en" style="hyphens:auto">hyphenation</p>', $context)->render();
        }
        $this->assertSame([['hyphenation', 'en'], ['hyphenation', 'en']], $provider->calls);
    }

    private static function provider(): object
    {
        return new class implements HyphenatorInterface {
            public array $calls = [];

            public function hyphenate(string $word, string $language): array
            {
                $this->calls[] = [$word, $language];

                return [5];
            }
        };
    }
}
