CHANGELOG
=========

8.3
---

 * Add `Tui::all()` to get the widgets added to the root container
 * Add `InputWidget::setPlaceholder()`, `setReadOnly()`, `setMaxLength()` and `setMasked()`, with their getters, and `InputWidget::getPrompt()`
 * Add `RendererInterface`, `FrameWriterInterface` and `FocusPolicyInterface` so that another rendering backend can draw the widget tree
 * Add `Tui::setFrameWriter()`, `Tui::getFrameWriter()` and `WidgetContext::getFrameWriter()` to select the writer of the frames on its own
 * Make `ScreenWriter`, the default frame writer, part of the public API, with the `$lineTransform` and `$overlayProvider` arguments to remove metadata from the lines and draw over the rows written again
 * Make `ChromeApplier` part of the public API, to draw the padding, border and background of widgets as the native renderer does
 * Add `Tui::setRenderer()` and `Tui::getRenderer()` to select the rendering backend, and accept a `RendererInterface` as the `$renderer` argument of `Tui::__construct()`
 * Make `Renderer`, the native renderer, part of the public API
 * Add `WidgetContext::getRenderer()`, `WidgetContext::resolveStyle()`, and `WidgetContext::renderWidgetAt()` to render a widget whose lines are drawn at a row and column of those of the widget rendering, so that its position is known, as `TabsWidget` and `CollapsibleWidget` do
 * [BC BREAK] Add the final `AbstractWidget::setState()` and `AbstractWidget::hasState()` for custom state flags matched by state selectors; a widget can no longer declare methods of these names
 * [BC BREAK] Add `TerminalInterface::pushTitle()` and `TerminalInterface::popTitle()` to save and restore the terminal window title; `Terminal` and `VirtualTerminal` restore the titles still pushed when they stop
 * Add `FocusManager::getKeybindings()` to inspect the resolved focus navigation bindings
 * Add `FocusManager::setTabIndex()`, `FocusManager::getTabIndex()` and `FocusManager::getCycle()` to order the focus cycle
 * Make `LineBufferInterface`, `ArrayLineBuffer` and `WidgetRect` part of the public API, as the types renderers return
 * Add `FocusManager::setTabStart()` and `FocusManager::isTabStart()` to leave the focus to the first Tab
 * Make `WidgetContext::getFocusManager()` part of the public API
 * Give an indeterminate `ProgressBarWidget` the `indeterminate` state
 * Add the `$previous` argument to `RenderException::__construct()`
 * Add `AbstractWidget::STATE_DISABLED`, and skip the widgets with the disabled state in the focus cycle; a focused widget that gets that state loses the focus and receives no input, and one the focus policy of the renderer no longer allows loses it once the next frame is rendered (`FocusManager::revalidateFocus()`), where the first widget added that could not take the focus yet takes it once it can
 * Add `BorderPattern::HEAVY`, `BorderPattern::DASHED`, `BorderPattern::DOTTED`, `BorderPattern::RING`, `BorderPattern::RING_THICK`, `BorderPattern::RING_INSET`, `BorderPattern::heavy()`, `BorderPattern::dashed()`, and `BorderPattern::dotted()`
 * Add colors and patterns by side and shaped corners to `Border`: the `$sideColors`, `$sidePatterns` and `$cornerShapes` arguments and properties, the `CornerShape` enum, and `Border::withWidths()`
 * Make `Border::wrapLines()` part of the public API, to draw a border around lines
 * Make `FigletFont` and `FigletRenderer` part of the public API, as `FontRegistry::get()` returns the former; add `FigletFont::getBaseline()`, and the `$letterSpacing`, `$wordSpacing`, `$trim` and `$caretPositions` arguments of `FigletRenderer::render()`
 * Make `StringUtils` part of the public API, to sanitize untrusted text with `StringUtils::sanitizeUtf8()` and `StringUtils::stripControlBytes()` and decode the control keys of a paste with `StringUtils::decodeCtrlLetterKeys()`
 * Make `Keybindings::getParser()` and `KeyParser::decodePrintable()` part of the public API, to read the text a key event types in a widget
 * Make `CellBuffer` and `SgrCodec` part of the public API, to draw ANSI-formatted lines over one another in a grid of terminal cells; add `CellBuffer::getCell()` and `CellBuffer::setCell()` to read and change a cell, the `$written` argument of `CellBuffer::writeAnsiLines()` to know the cells a line was written in, and the `$from`, `$to` and `$sequences` arguments of `CellBuffer::toLines()`
 * Keep the hyperlinks, the underline styles and colors of the lines drawn in a `CellBuffer`, and the cursor shape and color of their cursor marker, returned by `CellBuffer::getCursorPosition()`
 * Make a space without background, or concealed text, transparent in a transparent `CellBuffer` write whatever its foreground, and no longer join a zero-width character starting such a write to the cell under it
 * Add `CursorShape::SteadyBlock`, `CursorShape::SteadyUnderline`, `CursorShape::SteadyBar` and `CursorShape::steady()`, and the `$color` argument of `AnsiUtils::cursorMarker()`
 * Draw bidirectional text in visual order when the intl extension is available, the terminal set to its explicit BiDi mode while the TUI runs: the lines of widgets as left-to-right paragraphs, those of `InputWidget` and `EditorWidget` in the direction of their value; add `Bidi::isEnabled()` and `Bidi::setEnabled()` to check and override it, and `VisualOrderInterface` for widgets that reorder their lines themselves with `Bidi::direction()` and `Bidi::reorderLine()`, as do those that cut the lines of other widgets or add text of their own to them
 * Add `Bidi::needsReordering()`, `Bidi::levels()` and `Bidi::visualOrder()` to know where each grapheme of a line is drawn, like to place a cursor, and `Bidi::terminalReorders()`

8.2
---

 * Add `TerminalInterface::setProgramStatus()` and `TerminalInterface::clearProgramStatus()` to report the status of the program and its tasks with the Program Status Protocol (OSC 7501)
 * Add `Tui::getWidgetRect()` to know where a widget was drawn, so pointer events can be placed
 * Add `CollapsibleWidget` for collapsible detail/summary panels
 * Add `AbstractWidget::off()` to remove listeners registered with `AbstractWidget::on()`
 * Add `AnsiUtils::walkCells()` to iterate the cells and escape sequences of a rendered line
 * Add `AnsiUtils::sliceToWidth()` to extract a fixed-width range of columns from a line
 * Add `AbstractWidget::postRender()` to post-process a widget's finished lines, chrome included
 * Make `LoopClock` part of the public API
 * Dispatch paste lifecycle events through the terminal event dispatcher
 * Add `AbstractWidget::attachChild()` and `AbstractWidget::detachChild()` to wire child widgets
 * Add multi-select support to `SelectListWidget`
 * Make `SelectListWidget` wrap option labels and descriptions in aligned columns, and vertically expandable
 * Add `TabsWidget`
 * Add `$multiselect` as the third argument of `SelectListWidget::__construct()`, moving `$keybindings` to fourth position
 * Add `KeyBindingWidget` to display the keybindings of the focused widget
 * Add the `super`, `hyper` and `meta` modifiers to key ids, and `Key::super()`
 * Make a key id naming an unknown modifier match nothing instead of the bare key
 * Make `Keybindings` throw an `InvalidArgumentException` for a key id that has no key, names an unknown modifier or an unknown key

8.1
---

 * Introduce the component as experimental
