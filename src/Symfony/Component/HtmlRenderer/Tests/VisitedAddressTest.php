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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class VisitedAddressTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testHistoryNormalizesAddressesWithoutKeepingEmptyEntries(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<a href="/docs">docs</a>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $session->setVisitedLinks((static function (): iterable {
            yield ' /docs ';
            yield '';
            yield " \t\n";
            yield '/docs';
            yield '0';
        })());
        $this->assertSame(['/docs', '0'], $session->getVisitedLinks());
        $session->markVisited(' /about ');
        $session->markVisited('');
        $session->markVisited(" \t");
        $session->markVisited('/docs');
        $this->assertSame(['/docs', '0', '/about'], $session->getVisitedLinks());
        $session->setVisitedLinks([]);
        $this->assertSame([], $session->getVisitedLinks());
    }

    #[DataProvider('viewports')]
    public function testResolvedHistoryFollowsTheLiveBaseAndPreservesRawAddressMatching(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<base href="https://ex.test/dir/"><style>a{color:#0000ff}a:visited{color:#ff0000}</style><a id="relative" href="page.html">page</a><a id="absolute" href="https://ex.test/dir/page.html">same</a><a id="other" href="other.html">other</a>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $relative = $document->getElementById('relative');
        $absolute = $document->getElementById('absolute');
        $other = $document->getElementById('other');
        $source = $document->saveHtml();
        $session->setVisitedLinks(['https://ex.test/dir/page.html']);
        $result = $session->render();
        $this->assertSame('#ff0000', $result->getComputedStyle($relative)['color']);
        $this->assertSame('#ff0000', $result->getComputedStyle($absolute)['color']);
        $this->assertSame('#0000ff', $result->getComputedStyle($other)['color']);
        $this->assertSame($source, $document->saveHtml());
        $document->querySelector('base')->setAttribute('href', 'https://ex.test/new/');
        $result = $session->render();
        $this->assertSame('#0000ff', $result->getComputedStyle($relative)['color']);
        $this->assertSame('#ff0000', $result->getComputedStyle($absolute)['color']);
        $session->markVisited('page.html');
        $this->assertSame('#ff0000', $session->render()->getComputedStyle($relative)['color']);
        $this->assertSame($relative, $document->getElementById('relative'));
        $this->assertSame('page.html', $relative->getAttribute('href'));
    }

    #[DataProvider('viewports')]
    public function testActivationDispatchesAndRecordsTheResolvedDestinationUnlessPrevented(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<base href="https://ex.test/dir/"><a id="link" href=" page.html " target="_blank" download="report">page</a>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $link = $session->getDocument()->getElementById('link');
        $source = $session->getDocument()->saveHtml();
        $events = [];
        $session->on('link', static function (DocumentEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $remove = $session->on('link', static function (DocumentEvent $event): void { $event->preventDefault(); });
        $session->activate($link);
        $this->assertSame(['href' => 'https://ex.test/dir/page.html', 'target' => '_blank', 'download' => 'report'], $events[0]->data);
        $this->assertSame($link, $events[0]->target);
        $this->assertSame([], $session->getVisitedLinks());
        $remove();
        $session->activate($link);
        $this->assertCount(2, $events);
        $this->assertSame(['https://ex.test/dir/page.html'], $session->getVisitedLinks());
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $session->getDocument()->querySelector('base')->setAttribute('href', 'https://ex.test/new/');
        $session->activate($link);
        $this->assertSame('https://ex.test/new/page.html', $events[2]->data['href']);
        $this->assertSame(['https://ex.test/dir/page.html', 'https://ex.test/new/page.html'], $session->getVisitedLinks());
        $this->assertSame(' page.html ', $link->getAttribute('href'));
    }

    public static function viewports(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $width.'x'.$height.'@'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
