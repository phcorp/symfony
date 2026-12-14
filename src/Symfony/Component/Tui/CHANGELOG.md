CHANGELOG
=========

8.3
---

 * Add `RendererInterface`, `FrameWriterInterface` and `FocusPolicyInterface` so that another rendering backend can draw the widget tree
 * Add `RendererDecoratorInterface` for renderers that decorate another one, to find a renderer through its decorators
 * Add `RendererFocusPolicy`, the focus policy of a renderer, for a renderer decorating another one
 * Add `Tui::setRenderer()` and `Tui::getRenderer()` to select the rendering backend, and accept a `RendererInterface` as the `$renderer` argument of `Tui::__construct()`
 * Add `WidgetContext::getRenderer()` and `WidgetContext::resolveStyle()`
 * Preserve widget invalidations raised during rendering
 * Add `Tui::removeListener()` to remove listeners registered with `Tui::addListener()`
 * [BC BREAK] Add the final `AbstractWidget::setState()` and `AbstractWidget::hasState()` for custom state flags matched by state selectors; a widget can no longer declare methods of these names
 * [BC BREAK] Add `TerminalInterface::pushTitle()` and `TerminalInterface::popTitle()` to save and restore the terminal window title; `Terminal` and `VirtualTerminal` restore the titles still pushed when they stop
 * Add `FocusManager::getKeybindings()` to inspect the resolved focus navigation bindings
 * Add `FocusManager::setTabIndex()`, `FocusManager::getTabIndex()` and `FocusManager::getCycle()` to order the focus cycle
 * Make `LineBufferInterface` and `WidgetRect` part of the public API, as the types renderers return
 * Add `FocusManager::setTabStart()` and `FocusManager::isTabStart()` to leave the focus to the first Tab
 * Make `WidgetContext::getFocusManager()` part of the public API
 * Give an indeterminate `ProgressBarWidget` the `indeterminate` state
 * Add the `$previous` argument to `RenderException::__construct()`
 * Add `AbstractWidget::STATE_DISABLED`, and skip the widgets hidden by their style and those with the disabled state in the focus cycle; a focused widget that gets that state loses the focus and receives no input, and one the renderer no longer allows loses it after the next frame (`FocusManager::revalidateFocus()`)
 * Add `BorderPattern::HEAVY`, `BorderPattern::DASHED`, `BorderPattern::DOTTED`, `BorderPattern::RING`, `BorderPattern::RING_THICK`, `BorderPattern::RING_INSET`, `BorderPattern::heavy()`, `BorderPattern::dashed()`, `BorderPattern::dotted()` and `BorderPattern::corner()`
 * Add colors and patterns by side and shaped corners to `Border`: the `$sideColors`, `$sidePatterns` and `$cornerShapes` arguments and properties, `Border::getSidePattern()` and `Border::withWidths()`
 * Add `CursorShape::SteadyBlock`, `CursorShape::SteadyUnderline`, `CursorShape::SteadyBar` and `CursorShape::steady()`, and the `$color` argument of `AnsiUtils::cursorMarker()`
 * Draw bidirectional text in visual order when the intl extension is available, the terminal set to its explicit BiDi mode while the TUI runs: the lines of widgets as left-to-right paragraphs, those of `InputWidget` and `EditorWidget` in the direction of their value; add `Bidi::isAvailable()` and `Bidi::setEnabled()` to check and override it, and `VisualOrderInterface` for widgets that reorder their lines themselves
 * Add `AnsiUtils::splitAround()` and the `$hyphen` argument of `TextWrapper::wrapTextWithAnsi()`
 * Add `InputWidget::getPrompt()`, `SelectListWidget::getVisibleItems()`, `SelectListWidget::getSelectedIndex()`, `SelectListWidget::isMultiselect()`, `SettingsListWidget::getItems()` and `TabsWidget::getPosition()`, for renderers that draw widgets with other controls
 * Make `AbstractWidget::dispatch()` public, to dispatch events on a widget from a renderer
 * Add `AnsiCodeTracker::isBold()`, `isDim()`, `isItalic()`, `isUnderline()` and `isStrikethrough()`, and keep the colors set with colon sub-parameters, like `38:2::255:0:0`, across wrapped lines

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
