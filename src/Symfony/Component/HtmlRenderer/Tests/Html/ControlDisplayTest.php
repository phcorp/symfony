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
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\RenderSession;

class ControlDisplayTest extends TestCase
{
    public function testOnlyTheHtmlUserAgentStyleSheetTakesAControlOfATableDisplayOutOfTables()
    {
        foreach (['textarea' => '<textarea style="display:table-row"></textarea>', 'progress' => '<progress style="display:table-row"></progress>'] as $name => $control) {
            foreach ([null, ''] as $userAgent) {
                $result = new HtmlRenderer()->render('<!DOCTYPE html><div style="font:16px/20px monospace">'.$control.'<span>x</span></div>', new RenderingContext(400, 200, null, null, null, null, [], $userAgent));
                $span = $result->getBounds($result->getDocument()->querySelector('span'))[0];
                // With the HTML user agent style sheet, an inline block that the text follows; without, a table row that
                // an anonymous table, a block, takes out of the line of the text
                $this->assertSame(null === $userAgent, $span->x > 0.0, $name.(null === $userAgent ? ' with' : ' without').' the HTML user agent style sheet');
            }
        }
    }

    /**
     * Like Chrome in English (United States), whose formats Blink takes from the locale: MM/dd/yyyy, h:mm a with
     * two-digit fields, MMMM yyyy and Week ww, yyyy, each field showing its placeholder without a value.
     */
    public function testDateAndTimeInputsShowTheirValuesAndPlaceholdersAsTheirFieldsDo()
    {
        $inputs = [
            '<input type="date" value="2024-03-05">' => '03/05/2024',
            '<input type="date" value="0999-12-31">' => '12/31/0999',
            '<input type="date" value="2024-02-30">' => 'mm/dd/yyyy',
            '<input type="date">' => 'mm/dd/yyyy',
            '<input type="time" value="13:05">' => '01:05 PM',
            '<input type="time" value="00:05:07">' => '12:05:07 AM',
            '<input type="time" value="12:00:00.250">' => '12:00:00.250 PM',
            '<input type="time">' => '--:-- --',
            '<input type="time" step="1">' => '--:--:-- --',
            '<input type="time" step="0.5">' => '--:--:--.--- --',
            '<input type="datetime-local" value="2024-03-05T09:30">' => '03/05/2024, 09:30 AM',
            '<input type="datetime-local">' => 'mm/dd/yyyy, --:-- --',
            '<input type="month" value="2024-03">' => 'March 2024',
            '<input type="month">' => '--------- ----',
            '<input type="week" value="2024-W09">' => 'Week 09, 2024',
            '<input type="week">' => 'Week --, ----',
            // with the seconds and milliseconds that its minimum has
            '<input type="time" min="09:00:30">' => '--:--:-- --',
            '<input type="time" min="09:00:30.5" value="10:00">' => '10:00:00.000 AM',
            '<input type="time" min="09:00">' => '--:-- --',
            '<input type="time" min="9:00:30">' => '--:-- --',
            '<input type="datetime-local" min="2024-01-01T09:00:30" value="2024-03-05T09:30">' => '03/05/2024, 09:30:00 AM',
        ];
        foreach ($inputs as $input => $shown) {
            $result = new HtmlRenderer()->render('<!DOCTYPE html>'.$input, new RenderingContext(400, 200));
            $texts = array_values(array_filter(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'), static fn (string $text) => '' !== trim($text)));
            $this->assertSame($shown, implode('', $texts), $input);
        }
    }

    public function testATimeInputIsAsWideAsTheSecondsAndMillisecondsThatItsMinimumHas()
    {
        $result = new HtmlRenderer()->render('<!DOCTYPE html><input type="time"><br><input type="time" min="09:00:30"><br><input type="time" step="1"><br><input type="time" min="09:00:30.5">', new RenderingContext(800, 200));
        $widths = \array_map(static fn (\Dom\Element $input): float => $result->getBounds($input)[0]->width, iterator_to_array($result->getDocument()->querySelectorAll('input')));
        $this->assertGreaterThan($widths[0], $widths[1]);
        $this->assertSame($widths[2], $widths[1]);
        $this->assertGreaterThan($widths[1], $widths[3]);
    }

    public function testATimeInputIsAsWideAsTheSecondsAndMillisecondsThatItsValueHas()
    {
        $result = new HtmlRenderer()->render('<!DOCTYPE html><input type="time"><br><input type="time" value="13:45:30"><br><input type="time" step="1"><br><input type="time" value="13:45:30.5"><br><input type="time" step="0.5"><br><input type="datetime-local" value="2024-03-05T09:30"><br><input type="datetime-local" value="2024-03-05T09:30:00.5"><br><input type="datetime-local" step="0.5">', new RenderingContext(800, 300));
        $widths = \array_map(static fn (\Dom\Element $input): float => $result->getBounds($input)[0]->width, iterator_to_array($result->getDocument()->querySelectorAll('input')));
        $this->assertGreaterThan($widths[0], $widths[1]);
        $this->assertSame($widths[2], $widths[1]);
        $this->assertSame($widths[4], $widths[3]);
        $this->assertGreaterThan($widths[5], $widths[6]);
        $this->assertSame($widths[7], $widths[6]);
    }

    public function testAColorInputAlignsByItsTextWithoutTheHtmlUserAgentStyleSheet()
    {
        $result = new HtmlRenderer()->render('<!DOCTYPE html><div style="font:16px/20px serif">a<input id="c" type="color" value="#2563eb" style="padding:10px 2px;border:1px solid"><input id="t" value="#2563eb" style="padding:10px 2px;border:1px solid"></div>', new RenderingContext(400, 200, null, null, null, null, [], ''));
        $document = $result->getDocument();
        $this->assertSame($result->getBounds($document->getElementById('t'))[0]->y, $result->getBounds($document->getElementById('c'))[0]->y);
    }

    public function testAFocusedDateInputShowsItsRawEditableTextAndWhatIsTypedIntoIt()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input type="date">');
        $session = new RenderSession($document, new RenderingContext(400, 200));
        $texts = static fn (): string => implode('', array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type'] && '' !== trim($operation['text'])), 'text'));
        $this->assertSame('mm/dd/yyyy', $texts());
        $session->focus($document->querySelector('input'));
        $session->handleTextInput('2024-03-');
        $this->assertSame('2024-03-', $texts());
        $session->handleTextInput('2024-03-05');
        $this->assertSame('2024-03-05', $texts());
        $session->focus(null);
        $this->assertSame('03/05/2024', $texts());
    }

    public function testCompletionSuffixPaintsWithoutChangingValueTextPositions()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>input::suggestion{color:red}</style><input value="Fo">');
        $input = $document->querySelector('input');
        $result = (new RenderingFrame())->compute($document, new RenderingContext(400, 200), [[$input, ['value' => 'Fo', 'completion' => 'o']]]);
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']));
        $this->assertSame(['Fo', 'o'], array_column($texts, 'text'));
        $this->assertSame('#ff0000', $texts[1]['color']);
        $this->assertSame('Fo', $input->getAttribute('value'));
        $this->assertSame(2, $result->getTextPosition($input, $texts[1]['x'] + 4, $texts[1]['y'] + 4));
    }

    public function testEditableFallbackControlsDisplayExplicitPlaceholders()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>input:placeholder-shown{color:red}</style><input type="file" placeholder="Pick"><input type="color" placeholder="Color">');
        $inputs = $document->querySelectorAll('input');
        $result = (new RenderingFrame())->compute($document, new RenderingContext(400, 200, null, null, null, null, [], ''), [[$inputs[1], ['value' => '']]]);
        $texts = array_values(array_filter(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'), static fn (string $text) => '' !== $text));
        $this->assertSame(['Pick', 'Color'], $texts);
        $this->assertSame('red', $result->getComputedStyle($inputs[0])['color']);
        $this->assertSame('red', $result->getComputedStyle($inputs[1])['color']);
    }

    public function testFileInputShowsItsButtonAndNoPlaceholderWithTheDocumentDefaults()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input type="file" placeholder="Pick">');
        $result = (new RenderingFrame())->compute($document, new RenderingContext(400, 200), []);
        $texts = array_values(array_filter(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'), static fn (string $text) => '' !== $text));
        $this->assertSame(['Choose File', 'No file chosen'], $texts);
        $input = $document->querySelector('input');
        $this->assertCount(1, $result->getBounds($input));
        $this->assertGreaterThan(0.0, $result->getBounds($input, 'file-selector-button')[0]->width);
    }

    public function testTextareaValueAttributeDoesNotSpoofPlaceholderOrValidation()
    {
        $result = new HtmlRenderer()->render('<!DOCTYPE html><style>textarea:invalid{color:red}textarea:placeholder-shown{background-color:blue}</style><textarea value="Wrong" placeholder="Name" required></textarea>', new RenderingContext(400, 200));
        $style = $result->getComputedStyle($result->getDocument()->querySelector('textarea'));
        $this->assertSame('red', $style['color']);
        $this->assertSame('blue', $style['background-color']);
    }

    public function testInitialValuesPreserveNativeDefaultsAndStrictColorSwatches()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><textarea value="Wrong">

Actual</textarea><input type="file" value="ignored"><input type="color" value=" #AABBCC ">');
        $this->assertSame("\nActual", \Symfony\Component\HtmlRenderer\Form\ControlValue::initial($document->querySelector('textarea')));
        $this->assertSame('', \Symfony\Component\HtmlRenderer\Form\ControlValue::initial($document->querySelector('[type=file]')));
        $this->assertSame('#aabbcc', \Symfony\Component\HtmlRenderer\Form\ControlValue::initial($document->querySelector('[type=color]')));
        $this->assertSame('#aabbcc', \Symfony\Component\HtmlRenderer\Form\ControlValue::colorSwatch('#AABBCC'));
        $this->assertNull(\Symfony\Component\HtmlRenderer\Form\ControlValue::colorSwatch("#aabbcc\n"));
    }

    public function testLabelsAndTextareaContentsAreDistinctFromSubmittedValues()
    {
        $result = new HtmlRenderer()->render('<!DOCTYPE html><textarea value="Wrong">Actual</textarea><button value="sent"><span hidden>Wrong</span>Label</button><input type="submit"><input type="reset">', new RenderingContext(800, 400));
        $texts = array_values(array_filter(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'), static fn (string $text) => '' !== $text));
        $this->assertSame(['Actual', 'Label', 'Submit', 'Reset'], $texts);
    }

    public function testACheckboxKeepsTheBorderOfItsNativeLookAndLosesItWithout()
    {
        $borders = static function (string $style): array {
            $operations = new HtmlRenderer()->render('<!DOCTYPE html><input type=checkbox style="'.$style.'"><input type=radio style="'.$style.'">', new RenderingContext(800, 600))->getDisplayList()->getOperations();

            return array_values(\array_map(static fn (array $operation): array => [$operation['width'], $operation['height']], array_filter($operations, static fn (array $operation): bool => 'border' === $operation['type'])));
        };
        $this->assertSame([[13.0, 13.0], [13.0, 13.0]], $borders(''));
        $this->assertSame([], $borders('appearance:none'));
        $this->assertSame([[6.0, 6.0], [6.0, 6.0]], $borders('appearance:none;border:3px solid'));
    }
}
