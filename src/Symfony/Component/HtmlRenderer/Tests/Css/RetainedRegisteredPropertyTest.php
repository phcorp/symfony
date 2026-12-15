<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedRegisteredPropertyTest extends TestCase
{
    public function testInitialValueAndInheritance()
    {
        [$document, $resolver, $styles] = $this->resolve(<<<'CSS'
            @property --accent { syntax: '<color>'; inherits: true; initial-value: #ff0000 }
            @property --local { syntax: '<color>'; inherits: false; initial-value: #00ff00 }
            .box { --local: #0000ff; --plain: #123456 }
            p { color: var(--accent); background: var(--local) }
            CSS, '<div class="box" id="box"><p id="p">text</p></div>');
        $p = $document->getElementById('p');
        $this->assertSame('#ff0000', $styles[$p]['--accent'] ?? null, 'The initial value, set nowhere.');
        $this->assertSame('#0000ff', $styles[$document->getElementById('box')]['--local'] ?? null);
        $this->assertSame('#00ff00', $styles[$p]['--local'] ?? null, 'Not inherited: the initial value again.');
        $this->assertSame('#123456', $styles[$p]['--plain'] ?? null, 'Unregistered ones inherit.');
    }

    public function testInvalidRegistrationsAreIgnored()
    {
        [$document, $resolver, $styles] = $this->resolve(<<<'CSS'
            @property --a { syntax: '<color>'; initial-value: red }
            @property --b { syntax: '<color>'; inherits: false }
            @property --c { syntax: '*'; inherits: false }
            @property c { syntax: '*'; inherits: true; initial-value: red }
            CSS, '<div id="box"><p id="p">text</p></div>');
        $this->assertNull($styles[$document->getElementById('p')]['--a'] ?? null, 'No inherits descriptor.');
        $this->assertNull($styles[$document->getElementById('p')]['--b'] ?? null, 'No initial value for a typed syntax.');
    }

    public function testValuesAreCheckedAgainstTheSyntax()
    {
        [$document, $resolver, $styles] = $this->resolve(<<<'CSS'
            @property --tone { syntax: '<color>'; inherits: true; initial-value: #ff0000 }
            @property --gap { syntax: '<length> | auto'; inherits: false; initial-value: auto }
            @property --list { syntax: '<number>+'; inherits: false; initial-value: 1 2 }
            @property --bad { syntax: '<color>'; inherits: false; initial-value: 10px }
            .box { --tone: #00ff00; --gap: 2ch }
            .box p { --tone: 10ch; --gap: blue; --list: 1 x 3; --bad: red }
            .box .ok { --gap: auto; --list: 3 4.5 }
            .box .via { --tone: var(--missing, #0000ff) }
            CSS, '<div class="box" id="box"><p id="p">a</p><p id="ok" class="ok">b</p><p id="via" class="via">c</p></div>');
        $value = static fn (string $id, string $property) => $styles[$document->getElementById($id)][$property] ?? null;
        $this->assertSame('#00ff00', $value('p', '--tone'), 'Not a color: invalid, it inherits.');
        $this->assertSame('auto', $value('p', '--gap'), 'Not a length nor auto, and not inherited: the initial value.');
        $this->assertSame('1 2', $value('p', '--list'), 'One of the list is not a number.');
        $this->assertSame('auto', $value('ok', '--gap'));
        $this->assertSame('3 4.5', $value('ok', '--list'));
        $this->assertSame('var(--missing, #0000ff)', $resolver->getCascadeRecord($document->getElementById('via'))['cascaded']['--tone'], 'The original declaration remains recorded before substitution.');
        $this->assertSame('#0000ff', $value('via', '--tone'), 'The registered color is computed after substitution.');
        $this->assertSame('red', $value('p', '--bad'), 'An initial value not of the syntax: not registered, any value goes.');
    }

    public function testATypedCustomPropertyTransitions()
    {
        $session = (new HtmlRenderer())->createSession('<style>
            @property --tone { syntax: "<color>"; inherits: true; initial-value: #000000 }
            p { --tone: #000000; color: var(--tone); transition: --tone 1s linear }
            p:hover { --tone: #ffffff }
            </style><p id="p">text</p>', new RenderingContext(160, 64));
        $result = $session->render();
        $p = $session->getDocument()->getElementById('p');
        $source = $session->getDocument()->saveHtml();
        $bounds = $result->getBounds($p)[0];
        $session->handlePointerAt($bounds->x + 1, $bounds->y + 1);
        $session->render();
        $session->advance(0.5);
        $this->assertSame('#808080', $session->render()->getComputedStyle($p)['color'], 'Halfway, and what uses it follows.');
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testViewportRelativeInitialIsRegisteredAndUsedAgainstTheViewport()
    {
        $css = '@property --viewport { syntax: "<length>"; inherits: false; initial-value: 10vw } p { --viewport: blue; width: var(--viewport) }';
        $parser = new \Symfony\Component\HtmlRenderer\Css\CssParser();
        $parser->parse($css);
        $this->assertSame([false, '10vw', '<length>'], $parser->takeRegisteredProperties()['--viewport']);
        $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style><p id="p">Text</p>', new RenderingContext(640, 240));
        $this->assertSame(64.0, $session->render()->getBounds($session->getDocument()->getElementById('p'))[0]->width);
    }

    #[DataProvider('provideInitialIndependenceControls')]
    public function testInitialValuesRemainIndependentInsideAlternativeAndListSyntax(string $syntax, string $initial, string $specified, string $expected)
    {
        [$document, , $styles] = $this->resolve('@property --value { syntax: "'.$syntax.'"; inherits: false; initial-value: '.$initial.' } p { --value: '.$specified.' }', '<p id="p">Text</p>');
        $this->assertSame($expected, $styles[$document->getElementById('p')]['--value']);
    }

    public static function provideInitialIndependenceControls(): iterable
    {
        yield 'font-relative length' => ['<length>', '1em', 'blue', 'blue'];
        yield 'font-relative alternative' => ['<length> | auto', '1em', 'blue', 'blue'];
        yield 'font-relative list item' => ['<length>+', '1px 1em', 'blue', 'blue'];
        yield 'root-font-relative length' => ['<length>', '1rem', 'blue', 'blue'];
        yield 'independent absolute length' => ['<length>', '1px', 'blue', '1px'];
        yield 'symbolic current color initial' => ['<color>', 'currentcolor', '20px', 'currentcolor'];
        yield 'dependent variable' => ['<length>', 'var(--other)', 'blue', 'blue'];
    }

    private function resolve(string $css, string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString('<style>'.$css.'</style>'.$html, \LIBXML_NOERROR);
        $resolver = new StyleResolver();

        return [$document, $resolver, $resolver->resolve($document, 640, 384)];
    }
}
