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
use Symfony\Component\HtmlRenderer\Html\Details;

final class DetailsSummaryTest extends TestCase
{
    /**
     * Only the first <summary> child of a <details> is its summary, as summary() finds it.
     */
    #[DataProvider('provideDetails')]
    public function testOnlyTheFirstSummaryChildIsTheSummary(string $html)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body>'.$html);
        $details = $document->querySelector('details');
        $nodes = [...$details->childNodes, ...$document->querySelectorAll('summary'), $document->body];

        $this->assertSame(\array_map(static fn (\Dom\Node $node): bool => $node === Details::summary($details), $nodes), \array_map(static fn (\Dom\Node $node): bool => Details::isSummary($details, $node), $nodes));
    }

    public static function provideDetails(): iterable
    {
        yield 'first' => ['<details><summary>A</summary>text<p>p</p><summary>B</summary></details>'];
        yield 'after content' => ['<details>text<p>p</p><summary>A</summary><i>i</i><summary>B</summary><summary>C</summary></details>'];
        yield 'none' => ['<details>text<p>p</p></details>'];
        yield 'nested' => ['<details><div><summary>A</summary></div><summary>B</summary></details>'];
    }
}
