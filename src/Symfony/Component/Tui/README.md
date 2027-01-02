TUI Component
=============

The TUI component provides a terminal UI framework for building rich,
interactive CLI applications in PHP.

**This Component is experimental**.
[Experimental features](https://symfony.com/doc/current/contributing/code/experimental.html)
are not covered by Symfony's
[Backward Compatibility Promise](https://symfony.com/doc/current/contributing/code/bc.html).

Getting Started
---------------

```bash
composer require symfony/tui
```

```php
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\TextWidget;

$tui = new Tui(new StyleSheet()->addRule('.title', new Style()->withColor('green')));

$title = new TextWidget('What is your name?');
$title->addStyleClass('title');
$name = new InputWidget();
$name->onSubmit(static function (SubmitEvent $event) use ($title): void {
    $title->setText('Hello '.$event->getValue().'!');
});

$tui->add($title)->add($name);
$tui->run();
```

F6 and Shift+F6 move the focus between widgets. The intl extension enables drawing right-to-left text, like Arabic
and Hebrew, in visual order.

Rendering backends
------------------

Tui draws its widget tree with a renderer, its native one by default (`Tui::getRenderer()`). Another backend
implements `RendererInterface` (styles, layout, frames) and is selected with `Tui::setRenderer()` before the TUI
starts; implementing `FocusPolicyInterface` too decides which widgets take the focus and in what order, and
`ChromeApplier` draws the padding, border and background of widgets as the native renderer does. Widgets keep working
with any backend, which matches the custom states set with `AbstractWidget::setState()`.
The TuiHtml component (`symfony/tui-html`) integrates the standalone HtmlRenderer component with Tui; applications
using native widgets need neither package.

The frames are written to the terminal by a `FrameWriterInterface`, `ScreenWriter` by default (`Tui::getFrameWriter()`),
selected on its own with `Tui::setFrameWriter()` before the TUI starts: what the frames hold depends on the widgets,
not on the renderer. `ScreenWriter` takes a line transform, which removes from the lines metadata the terminal must not
receive, and an overlay provider, which gives sequences to draw over the rows written again, like glyphs taller than a
row. A widget checks the writer (`WidgetContext::getFrameWriter()`) before putting such metadata in its lines.

The lifecycle of a renderer:

 1. `Tui::setRenderer()`, before `Tui::start()`: the renderer gets the style sheets added so far (`addStyleSheet()`); if
    that fails, the previous renderer stays in place. The render caches of the widgets are cleared.
 2. Each frame: `renderFrame()` draws the tree; the focused widget is then asked again to the focus policy
    (`FocusPolicyInterface::allowsFocus()`), the tree drawn again if the focus moved, and the frame writer writes the
    lines. A widget that draws others has them drawn with `renderUnplacedWidgetLines()`, through
    `WidgetContext::renderWidget()`, or with `renderWidgetLinesAt()`, through `WidgetContext::renderWidgetAt()`, when it
    tells where it draws them, like a tab panel.
 3. Between frames: `resolveStyle()` and `getWidgetRect()` answer widgets and pointer events, and
    `orderFocusCycle()` is called on each focus move.
 4. `Tui::stop()`: the frame writer is closed (`FrameWriterInterface::close()`), and the terminal given back even
    when that fails. Started again, the TUI tells the frame writer (`FrameWriterInterface::restart()`) to write the
    next frame in full below what was printed in between.

Sponsor
-------

This package is looking for a [backer][1].

Help Symfony by [sponsoring][3] its development!

Resources
---------

 * [Documentation](https://symfony.com/doc/current/tui.html)
 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)

[1]: https://symfony.com/backers
[3]: https://symfony.com/sponsor
