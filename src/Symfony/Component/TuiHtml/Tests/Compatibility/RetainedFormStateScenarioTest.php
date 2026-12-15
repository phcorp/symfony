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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedFormStateScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalFormActionsKeepTheirOwnersValuesAndVisibleControls(string $fixture, Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $owner = $document->querySelector($options['focus']);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $session->getFocusedElement());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if ('css-selectors-forms' === $fixture) {
            $search = $document->getElementById('search');
            $email = $document->getElementById('email');
            $locked = $document->getElementById('locked');
            $plan = $document->getElementById('plan');
            $this->assertSame('', $session->getValue($search));
            $this->assertSame('ada@example.com', $session->getValue($email));
            $this->assertSame('42 (read-only, bold)', $session->getValue($locked));
            $this->assertSame('focus-search' === $variant ? 'green' : '#e5e5e5', $result->getComputedStyle($search)['color']);
            $this->assertSame('yellow', $result->getComputedStyle($search)['border-top-color']);
            $this->assertSame('red', $result->getComputedStyle($email)['border-top-color']);
            $this->assertSame('700', $result->getComputedStyle($locked)['font-weight']);
            $this->assertSame(['plan-changed' === $variant ? 'Free plan' : 'Pro plan (underlined, selected in the markup)'], $session->getSelectedValues($plan));
            $this->assertSame('plan-open' === $variant, [] !== $result->getBounds($plan, 'picker'));
            $markupDefault = $document->querySelector('#plan option[selected]');
            $this->assertSame('underline', $result->getComputedStyle($markupDefault)['text-decoration-line']);
            foreach ($document->querySelectorAll('input[type=radio]') as $index => $radio) {
                $this->assertSame(3 === $index, $session->isChecked($radio));
                $this->assertSame($index < 2 ? 'yellow' : '#e5e5e5', $result->getComputedStyle($radio)['color']);
            }
            $this->assertTrue($session->isChecked($document->querySelector('input[type=checkbox]')));
            foreach (['( )', '(•)', '[x]', 'Search…', 'Inside', 'Closed (cyan)'] as $text) {
                $this->assertStringContainsString($text, $paint);
            }
            $this->assertStringNotContainsString('Hidden', $paint);
            if ('plan-changed' === $variant) {
                $this->assertStringContainsString('Free plan', $paint);
            }
        } elseif ('html-input-types' === $fixture) {
            foreach (['Password' => 's3cr3t', 'Date' => '2026-11-05', 'Bad date (red)' => '', 'Time' => '09:30', 'Language' => 'Py'] as $label => $value) {
                $this->assertSame($value, $session->getValue($document->querySelector('[aria-label="'.$label.'"]')));
            }
            $this->assertSame('7', $session->getValue($owner));
            $this->assertSame($result->getComputedStyle($document->querySelector('[aria-label="Date"]'))['color'], $result->getComputedStyle($document->querySelector('[aria-label="Bad date (red)"]'))['color'], 'An invalid default value is sanitized to the empty string.');
            $this->assertStringContainsString('••••••', $paint);
            $this->assertStringNotContainsString('s3cr3t', $paint);
            $this->assertStringContainsString('#2563eb', $paint);
            $this->assertStringContainsString('Tell us about you', $paint);
            $this->assertNotEmpty($result->getBounds($owner, 'track'));
            $this->assertNotEmpty($result->getBounds($owner, 'thumb'));
            $thumb = $result->getBounds($owner, 'thumb')[0];
            $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, 80, [229, 229, 229], [0, 0, 0]);
            $this->assertSame(['●', [0, 0, 0], [229, 229, 229], '1'], $cells[(int) (($thumb->y + $thumb->height / 2) / 16)][(int) ($thumb->x / 8)]);
        } else {
            $this->assertSame(['php'], $session->getSelectedValues($owner));
            $this->assertSame(['a'], $session->getSelectedValues($document->querySelector('[aria-label=Tags]')));
            $this->assertSame('Ada', $session->getValue($document->getElementById('name')));
            $this->assertSame('Analytical engines', $session->getValue($document->getElementById('bio')));
            $this->assertSame([], $result->getBounds($owner, 'picker'));
            $this->assertSame([], $result->getBounds($document->querySelector('legend')));
            $disabled = $document->querySelector('#lang option[disabled]');
            $this->assertNotEmpty($result->getBounds($disabled));
            $this->assertGreaterThan(0., $result->getBounds($disabled)[0]->height);
            $this->assertTrue($disabled->hasAttribute('disabled'));
            $this->assertStringContainsString('Go', $paint);
            foreach (['PHP', 'Rust', 'Analytical engines', 'Details content', 'Saved'] as $text) {
                $this->assertStringContainsString($text, $paint);
            }
            $this->assertStringNotContainsString('Profile (hidden when condensed)', $paint);
            $session->handleKey(new KeyboardEvent('End'));
            $this->assertSame(['rust'], $session->getSelectedValues($owner));
            $this->assertSame($owner, $session->getFocusedElement());
            $this->assertSame('php', $document->querySelector('#lang option[selected]')->getAttribute('value'));
            $this->assertSame($source, $document->saveHtml());
        }
    }

    #[DataProvider('provideDensity')]
    public function testAuthorBoxSizingStillWinsOverTheTerminalControlDefault(Density $density)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>input{box-sizing:border-box;width:5ch;height:3lh;border:1px solid}</style><input type=radio checked><input type=checkbox checked>');
        [$session, $lines] = DocumentScenario::render($document, new ResourceLoader(), 60, 20, ['density' => $density->value], '#e5e5e5');
        foreach ($document->querySelectorAll('input') as $input) {
            $this->assertSame('border-box', $session->render()->getComputedStyle($input)['box-sizing']);
            $bounds = $session->render()->getBounds($input)[0];
            $this->assertSame(40.0, $bounds->width);
            $this->assertSame(48.0, $bounds->height);
        }
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        $this->assertStringContainsString('(•)', $paint);
        $this->assertStringContainsString('[x]', $paint);
    }

    public static function provideDensity(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-selectors-forms', 'html-input-types', 'forms'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['focus'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }
}
