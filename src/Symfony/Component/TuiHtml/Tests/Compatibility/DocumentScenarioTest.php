<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class DocumentScenarioTest extends TestCase
{
    public function testFullFixtureMatrixRetainsAllOriginalCases()
    {
        $cases = [];
        foreach (glob(__DIR__.'/../Fixtures/Compat/*.html') as $file) {
            foreach (FixtureVariants::fromHtml(file_get_contents($file)) as [$name, $options]) {
                $id = basename($file, '.html').'.'.$name;
                $this->assertArrayNotHasKey($id, $cases);
                $cases[$id] = $options;
            }
        }
        $this->assertCount(634, $cases);
        $this->assertSame(['keys' => 'f6,enter,down,enter'], $cases['html-select-dropdown.chosen']);
    }

    public function testScenarioUsesTheSameDictionaryAsTheOriginalConformancePath()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p lang="en" style="width:64px;font-size:16px;line-height:16px;hyphens:auto">hyphenation</p>');
        [$session] = DocumentScenario::render($document, new ResourceLoader(), 40, 12, [], '#e5e5e5');
        $operations = array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']);
        $this->assertSame(['hyphen-', 'ation'], array_column($operations, 'text'));
        $this->assertInstanceOf(\Symfony\Component\TuiHtml\Tests\Fixtures\WordListHyphenator::class, $session->getContext()->hyphenator);
        $this->assertSame('hyphenation', $document->querySelector('p')->textContent);
    }

    public function testFocusedPickerKeysConfirmWithoutMutatingDefaultSelection()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><select id="fruit"><option>A</option><option>B</option></select>');
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 40, 12, ['focus' => '#fruit', 'keys' => 'down,down,enter'], '#e5e5e5');
        $this->assertSame(['B'], $session->getSelectedValues($document->querySelector('select')));
        $this->assertStringContainsString('B', implode('', $lines));
        $this->assertFalse($document->querySelectorAll('option')[1]->hasAttribute('selected'));
        $this->assertSame([], $unsupported);
    }

    public function testUnsupportedActionsRemainExplicitAndMediaStateIsApplied()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p{color:light-dark(blue,yellow)}</style><p>Text</p>');
        [$session, , $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 40, 12, ['scheme' => 'light', 'highlight' => 'search:Text', 'text-sizing' => '1', 'unimplemented-action' => '1'], '#e5e5e5');
        $this->assertSame('#0000ff', $session->render()->getComputedStyle($document->querySelector('p'))['color']);
        $this->assertSame(['unimplemented-action'], $unsupported);
    }

    public function testExplicitDeviceAliasesParticipateInColorFunctionsAndGradients()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="color:light-dark(terminal-accent,yellow);background-image:linear-gradient(terminal-accent,transparent)">Text</p>');
        [$session] = DocumentScenario::render($document, new ResourceLoader(), 40, 12, ['scheme' => 'light'], '#e5e5e5', static fn (string $name, string $scheme): ?array => 'terminal-accent' === $name ? [[0.0, 0.0, 238 / 255], 1.0] : null);
        $this->assertSame('#0000ee', $session->render()->getComputedStyle($document->querySelector('p'))['color']);
        $gradients = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'gradient' === $op['type']));
        $this->assertSame([[0.0, 0.0, 238 / 255], 1.0], $gradients[0]['gradient']['stops'][0][0]);
    }
}
