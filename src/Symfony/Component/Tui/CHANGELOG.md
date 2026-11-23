CHANGELOG
=========

8.3
---

 * Add the `committedRegions` argument to `Tui`, `AbstractWidget::finalize()` and `AbstractWidget::transient()` to keep finished output in the scrollback of the terminal
 * Add `Tui::all()` to get the widgets added to the root container
 * Add `InputWidget::setPlaceholder()`, `setReadOnly()`, `setMaxLength()` and `setMasked()`, with their getters, and `InputWidget::getPrompt()`
 * Add `TextWidget::setTruncate()` to truncate or wrap the text after construction, and `TextWidget::setEllipsis()` to choose the ellipsis
 * Add a `group` key to the items of `SelectListWidget`, drawn as headings
 * Add `SelectListWidget::getItems()` and `SelectListWidget::getSelectedIndex()`
 * Add the `SteadyBlock`, `SteadyUnderline` and `SteadyBar` cases to `CursorShape` for a cursor that does not blink
 * Add the `heavy`, `dashed` and `dotted` border patterns, with their `border-heavy`, `border-dashed` and `border-dotted` utility classes
 * Make `EditorWidget` keep the column of the cursor when it moves up or down through shorter rows
 * Restore the title that the terminal had before `Terminal::setTitle()` when it stops
 * Break lines at zero-width spaces and soft hyphens, the latter drawn as a hyphen only where a line breaks
 * Add `InputWidget::setSuggestions()`, `getSuggestions()` and `getCompletion()` to complete the value while typing, with an `accept_suggestion` keybinding
 * Make `EditorWidget` scroll by rows instead of whole lines, so a line that wraps can be shown in part
 * Apply the color of the `::cursor` element to the cursor of the terminal
 * Add `AbstractWidget::setState()` and `AbstractWidget::hasState()` to define custom states matched by `:state()` selectors
 * Move the focus in the order of the widgets on the screen instead of the order they were added in
 * Add `EditorWidget::setPlaceholder()`, `setReadOnly()` and `setMaxLength()`, with their getters
 * Add `WidgetContext::renderWidgetAt()` so that `Tui::getWidgetRect()` knows where a widget draws its children, as it does now for `TabsWidget`, `CollapsibleWidget` and the submenus of `SettingsListWidget`
 * Add `FocusableInterface::setDisabled()` and `FocusableInterface::isDisabled()`, implemented by `FocusableTrait`, for widgets that the focus skips and that get no input, matched by `:disabled` selectors
 * Add `EditorWidget::setLineWrapping()` to scroll long lines sideways, and `EditorWidget::setFramed()` to remove the borders, with their getters
 * Follow the line breaking rules for punctuation, small kana and no-break characters in Chinese, Japanese and Korean text
 * Make the links of `MarkdownWidget` clickable in terminals that support hyperlinks (OSC 8), also when they wrap
 * Go to the first and last items of `SelectListWidget` and `SettingsListWidget` with Home and End
 * Add undo and redo to `InputWidget`, with the `undo` and `redo` keybindings of `EditorWidget`
 * Show the focus of `TabsWidget` with reverse video on the active tab, readable on light and dark terminals
 * Add `RendererInterface`, `FrameWriterInterface` and `FocusPolicyInterface` so that another rendering backend can draw the widget tree
 * Add `Tui::setFrameWriter()`, `Tui::getFrameWriter()` and `WidgetContext::getFrameWriter()` to select the writer of the frames on its own; a TUI that renders committed regions keeps its own
 * Make `ScreenWriter`, the default frame writer, part of the public API, with the `$lineTransform` and `$overlayProvider` arguments to remove metadata from the lines and draw over the rows written again
 * Make `ChromeApplier` part of the public API, to draw the padding, border and background of widgets as the native renderer does
 * Add `Tui::setRenderer()` and `Tui::getRenderer()` to select the rendering backend, and accept a `RendererInterface` as the `$renderer` argument of `Tui::__construct()`; a TUI that renders committed regions needs the native one
 * Make `Renderer`, the native renderer, part of the public API
 * Add `WidgetContext::getRenderer()` and `WidgetContext::resolveStyle()`
 * [BC BREAK] Add `TerminalInterface::pushTitle()` and `TerminalInterface::popTitle()` to save and restore the terminal window title; `Terminal` and `VirtualTerminal` restore the titles still pushed when they stop
 * Add `FocusManager::getKeybindings()` to inspect the resolved focus navigation bindings
 * Add `FocusManager::setTabIndex()`, `FocusManager::getTabIndex()` and `FocusManager::getCycle()` to order the focus cycle
 * Make `LineBufferInterface`, `ArrayLineBuffer` and `WidgetRect` part of the public API, as the types renderers return
 * Add `FocusManager::setTabStart()` and `FocusManager::isTabStart()` to leave the focus to the first Tab
 * Make `WidgetContext::getFocusManager()` part of the public API
 * Give an indeterminate `ProgressBarWidget` the `indeterminate` state, matched by `:state(indeterminate)`
 * Add the `$previous` argument to `RenderException::__construct()`
 * Add `FocusManager::revalidateFocus()`: a focused widget that the focus policy of the renderer no longer allows loses the focus once the next frame is rendered, and the first widget added that could not take the focus yet takes it once it can
 * Add `BorderPattern::RING`, `BorderPattern::RING_THICK` and `BorderPattern::RING_INSET`
 * Add colors and patterns by side and shaped corners to `Border`: the `$sideColors`, `$sidePatterns` and `$cornerShapes` arguments and properties, the `CornerShape` enum, and `Border::withWidths()`
 * Make `Border::wrapLines()` part of the public API, to draw a border around lines
 * Make `FigletFont` and `FigletRenderer` part of the public API, as `FontRegistry::get()` returns the former; add `FigletFont::getBaseline()`, and the `$letterSpacing`, `$wordSpacing`, `$trim` and `$caretPositions` arguments of `FigletRenderer::render()`
 * Make `StringUtils` part of the public API, to sanitize untrusted text with `StringUtils::sanitizeUtf8()` and `StringUtils::stripControlBytes()` and decode the control keys of a paste with `StringUtils::decodeCtrlLetterKeys()`
 * Make `Keybindings::getParser()` and `KeyParser::decodePrintable()` part of the public API, to read the text a key event types in a widget
 * Make `CellBuffer` and `SgrCodec` part of the public API, to draw ANSI-formatted lines over one another in a grid of terminal cells; add `CellBuffer::getCell()` and `CellBuffer::setCell()` to read and change a cell, the `$written` argument of `CellBuffer::writeAnsiLines()` to know the cells a line was written in, and the `$from`, `$to` and `$sequences` arguments of `CellBuffer::toLines()`
 * Keep the hyperlinks, the underline styles and colors of the lines drawn in a `CellBuffer`, and the cursor shape and color of their cursor marker, returned by `CellBuffer::getCursorPosition()`
 * Make a space without background, or concealed text, transparent in a transparent `CellBuffer` write whatever its foreground, and no longer join a zero-width character starting such a write to the cell under it
 * Add `CursorShape::steady()`
 * Draw bidirectional text in visual order when the intl extension is available, the terminal set to its explicit BiDi mode while the TUI runs: the lines of widgets as left-to-right paragraphs, those of `InputWidget` and `EditorWidget` in the direction of their value; add `Bidi::isEnabled()` and `Bidi::setEnabled()` to check and override it, and `VisualOrderInterface` for widgets that reorder their lines themselves with `Bidi::direction()` and `Bidi::reorderLine()`, as do those that cut the lines of other widgets or add text of their own to them
 * Add `Bidi::needsReordering()`, `Bidi::levels()` and `Bidi::visualOrder()` to know where each grapheme of a line is drawn, like to place a cursor, and `Bidi::terminalReorders()`
 * Add `SelectListWidget::getVisibleItems()`, `SelectListWidget::isMultiselect()`, `SettingsListWidget::getItems()` and `TabsWidget::getPosition()`, for renderers that draw widgets with other controls
 * Make `AbstractWidget::dispatch()` public, to dispatch events on a widget from a renderer
 * Add `AnsiCodeTracker::isBold()`, `isDim()`, `isItalic()`, `isUnderline()`, `isStrikethrough()`, `isInverse()`, `isHidden()`, `getForeground()` and `getBackground()`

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
