import UIKit

func mobileColor(_ value: JSON?, _ fallback: UIColor = .label) -> UIColor {
  guard let color = RGB(hex: value?.stringValue) else { return fallback }
  return UIColor(red: color.red, green: color.green, blue: color.blue, alpha: 1)
}
func mobileRuns(_ runs: [JSON], font: UIFont, base: [String: JSON] = [:]) -> NSAttributedString {
  let result = NSMutableAttributedString(string: "")
  for value in runs {
    guard let run = value.objectValue else { continue }
    var traits: UIFontDescriptor.SymbolicTraits = []
    if (run["b"]?.boolValue ?? base["bold"]?.boolValue) == true { traits.insert(.traitBold) }
    if (run["i"]?.boolValue ?? base["italic"]?.boolValue) == true { traits.insert(.traitItalic) }
    let selected =
      font.fontDescriptor.withSymbolicTraits(traits).map {
        UIFont(descriptor: $0, size: font.pointSize)
      } ?? font
    var color = mobileColor(run["fg"] ?? base["fg"])
    var background = run["bg"] == nil ? nil : mobileColor(run["bg"], .clear)
    if run["r"]?.boolValue == true { (color, background) = (background ?? .systemBackground, color) }
    if (run["d"]?.boolValue ?? base["dim"]?.boolValue) == true {
      color = color.withAlphaComponent(0.6)
    }
    var attributes: [NSAttributedString.Key: Any] = [.font: selected, .foregroundColor: color]
    if let background { attributes[.backgroundColor] = background }
    if (run["s"]?.boolValue ?? base["strike"]?.boolValue) == true {
      attributes[.strikethroughStyle] = NSUnderlineStyle.single.rawValue
    }
    if (run["u"]?.boolValue ?? base["underline"]?.boolValue) == true {
      attributes[.underlineStyle] = NSUnderlineStyle.single.rawValue
    }
    result.append(NSAttributedString(string: run["t"]?.stringValue ?? "", attributes: attributes))
  }
  return result
}

func mobileLimit(before: String, after: String, limit: Int?) -> String {
  guard let limit else { return after }
  let old = Array(before.unicodeScalars)
  let next = Array(after.unicodeScalars)
  guard next.count > max(limit, old.count) else { return after }
  var prefix = 0
  var suffix = 0
  while prefix < old.count && prefix < next.count && old[prefix] == next[prefix] { prefix += 1 }
  while suffix < old.count - prefix && suffix < next.count - prefix
    && old[old.count - 1 - suffix] == next[next.count - 1 - suffix]
  { suffix += 1 }
  let room = max(0, max(limit, old.count) - prefix - suffix)
  return String(String.UnicodeScalarView(next.prefix(prefix + room)))
    + String(String.UnicodeScalarView(next.suffix(suffix)))
}

final class ActionButton: UIButton {
  var action: (() -> Void)?
  init() {
    super.init(frame: .zero)
    addTarget(self, action: #selector(pressed), for: .touchUpInside)
  }
  required init?(coder: NSCoder) { fatalError() }
  override var intrinsicContentSize: CGSize {
    let size = super.intrinsicContentSize
    return CGSize(width: size.width, height: max(44, size.height))
  }
  @objc func pressed() { action?() }
}
final class ActionSwitch: UISwitch {
  var action: ((Bool) -> Void)?
  init() {
    super.init(frame: .zero)
    addTarget(self, action: #selector(changed), for: .valueChanged)
  }
  required init?(coder: NSCoder) { fatalError() }
  @objc func changed() { action?(isOn) }
}
final class ActionSlider: UISlider {
  var action: ((Double) -> Void)?
  init() {
    super.init(frame: .zero)
    addTarget(self, action: #selector(changed), for: .valueChanged)
  }
  required init?(coder: NSCoder) { fatalError() }
  @objc func changed() { action?(Double(value)) }
}
final class MobileField: UITextField, UITextFieldDelegate {
  var props = [String: JSON]()
  var action: ((String, String?) -> Void)?
  var committed = ""
  var onCommit: ((String) -> Void)?
  var programmatic = false
  var composing = false
  init() {
    super.init(frame: .zero)
    borderStyle = .roundedRect
    delegate = self
    returnKeyType = .done
    addTarget(self, action: #selector(changed), for: .editingChanged)
    addTarget(self, action: #selector(began), for: .editingDidBegin)
    addTarget(self, action: #selector(finished), for: .editingDidEnd)

  }
  required init?(coder: NSCoder) { fatalError() }
  override var intrinsicContentSize: CGSize {
    let size = super.intrinsicContentSize
    return CGSize(width: size.width, height: max(44, size.height))
  }
  func update(_ props: [String: JSON]) {
    self.props = props
    let value = props["value"]?.stringValue ?? ""
    if text != value {
      programmatic = true
      text = value
      programmatic = false
    }
    committed = value
    placeholder = props["placeholder"]?.stringValue ?? props["prompt"]?.stringValue
    accessibilityLabel = props["label"]?.stringValue ?? placeholder
  }
  override func setMarkedText(_ markedText: String?, selectedRange: NSRange) {
    composing = true
    super.setMarkedText(markedText, selectedRange: selectedRange)
  }
  override func unmarkText() {
    super.unmarkText()
    composing = false
    changed()
  }
  /// Over a document: its font, in the height it gives.
  func compact(_ font: UIFont) {
    self.font = font
    borderStyle = .none
    backgroundColor = .secondarySystemBackground
    layer.borderWidth = 1
    layer.borderColor = UIColor.systemGray3.cgColor
    layer.cornerRadius = 4
    let padding = UIView(frame: CGRect(x: 0, y: 0, width: 5, height: 1))
    leftView = padding
    leftViewMode = .always
  }
  @objc func began() { action?("focus", nil) }
  @objc func finished() {
    changed()
    onCommit?(text ?? "")
  }
  @objc func changed() {
    guard !programmatic, !composing, markedTextRange == nil else { return }
    let value = mobileLimit(before: committed, after: text ?? "", limit: MaxLength.limit(props))
    if text != value { text = value }
    guard value != committed else { return }
    committed = value
    action?("change", value)
  }
  func textFieldShouldReturn(_ textField: UITextField) -> Bool {
    changed()
    action?("submit", text ?? "")
    return true
  }
  func textField(
    _ textField: UITextField, shouldChangeCharactersIn range: NSRange,
    replacementString string: String
  ) -> Bool {
    if composing || markedTextRange != nil { return true }
    let allowed = MaxLength.allowed(
      current: text ?? "", range: range, replacement: string, limit: MaxLength.limit(props))
    guard allowed != string else { return true }
    text = ((text ?? "") as NSString).replacingCharacters(in: range, with: allowed)
    changed()
    return false
  }
}
final class MobileEditor: UITextView, UITextViewDelegate {
  var composing = false
  var props = [String: JSON]()
  var action: ((String, String?) -> Void)?
  var committed = ""
  init() {
    super.init(frame: .zero, textContainer: nil)
    delegate = self
    font = .systemFont(ofSize: 14)
    layer.borderWidth = 1
    layer.borderColor = UIColor.separator.cgColor
    layer.cornerRadius = 5
    let toolbar = UIToolbar()
    toolbar.sizeToFit()
    toolbar.items = [
      UIBarButtonItem(systemItem: .flexibleSpace),
      UIBarButtonItem(title: "Submit", style: .done, target: self, action: #selector(submit)),
    ]
    inputAccessoryView = toolbar
  }
  required init?(coder: NSCoder) { fatalError() }
  override var intrinsicContentSize: CGSize {
    CGSize(
      width: UIView.noIntrinsicMetric,
      height: max(
        44,
        (font?.lineHeight ?? 17) * CGFloat(props["minLines"]?.intValue ?? 3)
          + textContainerInset.top + textContainerInset.bottom))
  }
  func update(_ props: [String: JSON]) {
    self.props = props
    invalidateIntrinsicContentSize()
    let value = props["value"]?.stringValue ?? ""
    if text != value { text = value }
    committed = value
  }
  override func setMarkedText(_ markedText: String?, selectedRange: NSRange) {
    composing = true
    super.setMarkedText(markedText, selectedRange: selectedRange)
  }
  override func unmarkText() {
    super.unmarkText()
    composing = false
    textViewDidChange(self)
  }
  func textViewDidBeginEditing(_ textView: UITextView) { action?("focus", nil) }
  func textViewDidEndEditing(_ textView: UITextView) { textViewDidChange(self) }
  func textViewDidChange(_ textView: UITextView) {
    guard !composing, markedTextRange == nil, text != committed else { return }
    let value = mobileLimit(before: committed, after: text, limit: MaxLength.limit(props))
    if text != value { text = value }
    committed = value
    action?("change", value)
  }
  func textView(
    _ textView: UITextView, shouldChangeTextIn range: NSRange, replacementText string: String
  ) -> Bool {
    if composing || markedTextRange != nil { return true }
    let allowed = MaxLength.allowed(
      current: text, range: range, replacement: string, limit: MaxLength.limit(props))
    guard allowed != string else { return true }
    text = (text as NSString).replacingCharacters(in: range, with: allowed)
    textViewDidChange(self)
    return false
  }
  override var keyCommands: [UIKeyCommand]? {
    [
      UIKeyCommand(
        title: "Submit", action: #selector(submit), input: "\r", modifierFlags: [.command]),
      UIKeyCommand(
        title: "Submit", action: #selector(submit), input: "\r", modifierFlags: [.control]),
    ]
  }
  @objc func submit() {
    textViewDidChange(self)
    action?("submit", text)
  }
}
final class MobileNumber: UIStackView {
  let field = MobileField()
  let stepper = UIStepper()
  var props = [String: JSON]()
  var action: ((String, String?) -> Void)?
  var previous = 0.0
  init() {
    super.init(frame: .zero)
    axis = .horizontal
    spacing = 4
    field.keyboardType = .numbersAndPunctuation
    field.action = { [weak self] name, value in self?.action?(name, value) }
    addArrangedSubview(field)
    addArrangedSubview(stepper)
    stepper.minimumValue = -1_000_000
    stepper.maximumValue = 1_000_000
    stepper.addTarget(self, action: #selector(changed), for: .valueChanged)
  }
  required init(coder: NSCoder) { fatalError() }
  func update(_ props: [String: JSON]) {
    self.props = props
    field.update(props)
    previous = 0
    stepper.value = 0
  }
  @objc func changed() {
    let range = Stepping.range(props)
    let current = Double(field.text ?? "")
    let value = Stepping.step(
      current?.isFinite == true ? field.text ?? "" : "", by: stepper.value > previous ? 1 : -1,
      min: range.min, max: range.max, step: range.step)
    previous = stepper.value
    field.text = value
    field.changed()
  }
  override func becomeFirstResponder() -> Bool { field.becomeFirstResponder() }
}

final class CanvasInput: UITextView {
  var composing = false
  override func setMarkedText(_ markedText: String?, selectedRange: NSRange) {
    composing = true
    super.setMarkedText(markedText, selectedRange: selectedRange)
  }
  var backspace: (() -> Void)?
  var keyboard: ((UIKey) -> Bool)?
  var pasteText: ((String) -> Void)?
  override func paste(_ sender: Any?) {
    if let text = UIPasteboard.general.string { pasteText?(text) }
  }
  override func pressesBegan(_ presses: Set<UIPress>, with event: UIPressesEvent?) {
    let remaining = Set(
      presses.filter { press in
        guard markedTextRange == nil, let key = press.key else { return true }
        return keyboard?(key) != true
      })
    if !remaining.isEmpty { super.pressesBegan(remaining, with: event) }
  }
  override func unmarkText() {
    super.unmarkText()
    composing = false
    delegate?.textViewDidChange?(self)
  }
  override func deleteBackward() {
    if text.isEmpty { backspace?() } else { super.deleteBackward() }
  }
}
final class MobileCanvas: UIView, UITextViewDelegate, UIGestureRecognizerDelegate {
  var props = [String: JSON]()
  let cell: CellSize
  let font: UIFont
  var pointer: ((Pointer) -> Void)?
  var key: ((String, String?) -> Void)?
  var pasteText: ((String) -> Void)?
  var onFocused: (() -> Void)?
  var panScroll: Bool?
  /// Where the controls of a surface are, and what is seen of them, in points from its corner.
  var placements = [Int: (frame: CGRect, clip: CGRect?)]()
  let painter: SurfacePainter
  /// What a `surface` draws; nil for a canvas.
  var ops: [SurfaceOp]?
  var resized: ((CGSize) -> Void)?
  var sentSize = CGSize.zero
  /// Scrolls on once the finger left, slower and slower.
  var momentum: CADisplayLink?
  var velocity = CGPoint.zero
  var momentumPoint = CGPoint.zero
  /// Where the input method composes on a surface.
  var caret: CGRect? {
    for case .fill(let rect, _, _, let caret) in ops ?? [] where caret { return rect }
    return nil
  }
  let input = CanvasInput()
  init(cell: CellSize, font: UIFont, painter: SurfacePainter) {
    self.cell = cell
    self.font = font
    self.painter = painter
    super.init(frame: .zero)
    backgroundColor = .systemBackground
    contentMode = .redraw
    clipsToBounds = true
    input.delegate = self
    input.font = font
    input.textColor = .clear
    input.backgroundColor = .clear
    input.textContainerInset = .zero
    input.textContainer.lineFragmentPadding = 0
    input.autocorrectionType = .no
    input.isScrollEnabled = false
    input.isUserInteractionEnabled = false
    input.pasteText = { [weak self] text in self?.pasteText?(text) }
    input.backspace = { [weak self] in self?.key?("backspace", nil) }
    input.keyboard = { [weak self] key in
      guard let self else { return false }
      let code = key.keyCode.rawValue
      let names: [Int: String] = [
        40: "enter", 41: "escape", 42: "backspace", 43: "tab", 74: "home", 75: "page_up",
        76: "delete", 77: "end", 78: "page_down", 79: "right", 80: "left", 81: "down", 82: "up",
      ]
      var name = names[code]
      if (58...69).contains(code) { name = "f\(code-57)" }
      if (104...115).contains(code) { name = "f\(code-91)" }
      let flags = key.modifierFlags
      // Option types characters of its own, like @ or [: text, not a shortcut
      if name == nil,
        Self.types(key.characters, instead: key.charactersIgnoringModifiers, with: flags)
      {
        return false
      }
      if name == nil && (!flags.intersection([.control, .alternate, .command]).isEmpty) {
        name = key.charactersIgnoringModifiers.lowercased()
      }
      guard let name else { return false }
      let modifiers =
        (flags.contains(.control) ? "ctrl+" : "") + (flags.contains(.shift) ? "shift+" : "")
        + (flags.contains(.alternate) ? "alt+" : "") + (flags.contains(.command) ? "super+" : "")
      self.key?(modifiers + name, nil)
      return true
    }
    addSubview(input)
    let tap = UITapGestureRecognizer(target: self, action: #selector(tapped(_:)))
    tap.delegate = self
    addGestureRecognizer(tap)
    let pan = UIPanGestureRecognizer(target: self, action: #selector(panned(_:)))
    pan.delegate = self
    addGestureRecognizer(pan)
    setContentHuggingPriority(.defaultLow, for: .vertical)
  }
  required init?(coder: NSCoder) { fatalError() }
  static func types(_ text: String, instead plain: String, with flags: UIKeyModifierFlags) -> Bool {
    flags.contains(.alternate) && flags.intersection([.control, .command]).isEmpty
      && !text.isEmpty && text != plain
      && text.unicodeScalars.allSatisfy {
        $0.value >= 32 && !(0xF700...0xF8FF).contains($0.value)
      }
  }
  override var canBecomeFirstResponder: Bool { props["focusable"]?.boolValue == true }
  override func becomeFirstResponder() -> Bool {
    guard canBecomeFirstResponder else { return false }
    onFocused?()
    updateKeyboard()
    return input.becomeFirstResponder()
  }
  /// The keyboard on screen is for a field of the document: without one, only hardware keys are read.
  func updateKeyboard() {
    guard ops != nil else { return }
    input.tintColor = .clear
    guard (input.inputView == nil) != (caret != nil) else { return }
    input.inputView = caret == nil ? UIView() : nil
    if input.isFirstResponder { input.reloadInputViews() }
  }
  override var intrinsicContentSize: CGSize {
    // A surface takes the room its parent has
    if ops != nil { return CGSize(width: UIView.noIntrinsicMetric, height: 120) }
    return CGSize(
      width: Double(props["columns"]?.intValue ?? 40) * cell.width,
      height: Double(max(1, props["lines"]?.arrayValue?.count ?? 1)) * cell.height)
  }
  override func layoutSubviews() {
    super.layoutSubviews()
    if ops != nil, sentSize != bounds.size, bounds.width > 0, bounds.height > 0 {
      sentSize = bounds.size
      resized?(bounds.size)
    }
    for view in subviews where view !== input {
      guard let (frame, clip) = placements[view.tag] else { continue }
      view.frame = frame
      if let clip {
        let mask = CAShapeLayer()
        mask.path = UIBezierPath(rect: clip.offsetBy(dx: -frame.minX, dy: -frame.minY)).cgPath
        view.layer.mask = mask
      } else {
        view.layer.mask = nil
      }
    }
    let spoken = UIAccessibilityElement(accessibilityContainer: self)
    spoken.accessibilityLabel =
      ops.map { ops in
        ops.compactMap { op -> String? in
          if case .text(_, let text, _, _, _, _, _) = op { return text }
          return nil
        }.joined(separator: " ")
      }
      ?? (props["lines"]?.arrayValue ?? []).map { line in
        (line.arrayValue ?? []).compactMap { $0["t"]?.stringValue }.joined()
      }.joined(separator: "\n")
    spoken.accessibilityTraits = .staticText
    spoken.accessibilityFrameInContainerSpace = bounds
    accessibilityElements = [spoken] + subviews.filter { $0 !== input }
    if ops != nil {
      input.frame = CGRect(
        x: caret?.minX ?? 0, y: caret?.minY ?? 0, width: max(100, bounds.width / 2),
        height: max(20, caret?.height ?? 0))
      return
    }
    let cursor = props["cursor"]?.arrayValue?.compactMap(\.intValue) ?? [0, 0]
    input.frame = CGRect(
      x: Double(cursor.count > 1 ? cursor[1] : 0) * cell.width,
      y: Double(cursor.first ?? 0) * cell.height, width: max(100, bounds.width / 2),
      height: cell.height * 2)
  }
  override func draw(_ rect: CGRect) {
    if let ops, let context = UIGraphicsGetCurrentContext() {
      painter.draw(ops, in: context, scale: Double(traitCollection.displayScale))
      drawMarked()
      return
    }
    guard let lines = props["lines"]?.arrayValue else { return }
    for (row, line) in lines.enumerated() {
      mobileRuns(line.arrayValue ?? [], font: font).draw(
        at: CGPoint(x: 0, y: Double(row) * cell.height))
    }
    drawMarked()
  }
  func drawMarked() {
    if let marked = input.markedTextRange, let text = input.text(in: marked), !text.isEmpty {
      NSAttributedString(
        string: text,
        attributes: [
          .font: font, .foregroundColor: UIColor.label,
          .underlineStyle: NSUnderlineStyle.single.rawValue,
        ]
      ).draw(at: input.frame.origin)
    }
  }
  func gestureRecognizer(_ gesture: UIGestureRecognizer, shouldReceive touch: UITouch) -> Bool {
    momentum?.invalidate()
    momentum = nil
    if touch.view === self { return true }
    // A document scrolls from its controls too, but those a finger drags
    guard ops != nil, gesture is UIPanGestureRecognizer else { return false }
    var view = touch.view
    while let next = view, next !== self {
      if next is UISlider || next is UITextView { return false }
      view = next.superview
    }
    return view === self
  }
  /// What happens at a point: its cell, and on a surface the point itself.
  private func send(
    _ action: String, _ point: CGPoint, button: String? = nil, rows: Int? = nil,
    columns: Int? = nil, delta: CGPoint? = nil
  ) {
    var value = Pointer(
      action: action, row: Int(floor(point.y / cell.height)),
      column: Int(floor(point.x / cell.width)), button: button, rows: rows, columns: columns)
    if ops != nil {
      value.x = Double(point.x)
      value.y = Double(point.y)
      value.dx = delta.map { Double($0.x) }
      value.dy = delta.map { Double($0.y) }
    }
    pointer?(value)
  }
  @objc func tapped(_ gesture: UITapGestureRecognizer) {
    let point = gesture.location(in: self)
    if canBecomeFirstResponder { onFocused?() }
    send("press", point, button: "left")
    send("release", point, button: "left")
    send("leave", point)
    if ops != nil || props["cursor"]?.arrayValue != nil { _ = becomeFirstResponder() }
  }
  @objc func panned(_ gesture: UIPanGestureRecognizer) {
    let point = gesture.location(in: self)
    let translation = gesture.translation(in: self)
    if gesture.state == .began {
      panScroll = abs(translation.y) >= abs(translation.x)
      if panScroll == false {
        if canBecomeFirstResponder { onFocused?() }
        send(
          "press", CGPoint(x: point.x - translation.x, y: point.y - translation.y), button: "left")
      }
    }
    if panScroll == false {
      send(
        gesture.state == .ended ? "release" : gesture.state == .cancelled ? "leave" : "move", point,
        button: gesture.state == .cancelled ? nil : "left")
    } else if ops != nil {
      let delta = CGPoint(
        x: gesture.numberOfTouches > 1 ? -translation.x : 0, y: -translation.y)
      if delta != .zero {
        send("wheel", point, rows: 0, columns: 0, delta: delta)
        gesture.setTranslation(.zero, in: self)
      }
      let speed = gesture.velocity(in: self)
      if gesture.state == .ended, abs(speed.y) > 100 {
        velocity = CGPoint(x: 0, y: -speed.y)
        momentumPoint = point
        let link = CADisplayLink(target: WeakTarget(self), selector: #selector(WeakTarget.step(_:)))
        link.add(to: .main, forMode: .common)
        momentum = link
        panScroll = nil
        return
      }
    } else {
      let rows = Int((-translation.y / cell.height).rounded(.towardZero))
      let columns =
        gesture.numberOfTouches > 1 ? Int((-translation.x / cell.width).rounded(.towardZero)) : 0
      if rows != 0 || columns != 0 {
        send("wheel", point, rows: rows, columns: columns)
        gesture.setTranslation(.zero, in: self)
      }
    }
    if gesture.state == .ended || (gesture.state == .cancelled && panScroll != false) {
      send("leave", point)
    }
    if gesture.state == .ended || gesture.state == .cancelled { panScroll = nil }
  }
  func scrollOn(_ link: CADisplayLink) {
    let elapsed = min(0.1, link.targetTimestamp - link.timestamp)
    send(
      "wheel", momentumPoint, rows: 0, columns: 0,
      delta: CGPoint(x: 0, y: velocity.y * elapsed))
    // As UIScrollView's normal deceleration: 0.998 a millisecond
    velocity.y *= pow(0.998, elapsed * 1000)
    if abs(velocity.y) < 20 || window == nil {
      link.invalidate()
      momentum = nil
      send("leave", momentumPoint)
    }
  }
  func textView(
    _ textView: UITextView, shouldChangeTextIn range: NSRange, replacementText text: String
  ) -> Bool {
    if input.markedTextRange == nil && text == "\n" {
      key?("enter", nil)
      return false
    }
    return true
  }
  func textViewDidBeginEditing(_ textView: UITextView) { onFocused?() }
  func textViewDidChange(_ textView: UITextView) {
    guard !input.composing, input.markedTextRange == nil else {
      setNeedsDisplay()
      return
    }
    let text = input.text ?? ""
    input.text = ""
    for scalar in text.unicodeScalars where scalar.value >= 32 && scalar.value != 127 {
      let value = String(scalar)
      key?(value == " " ? "space" : value, value)
    }
    setNeedsDisplay()
  }
}
/// A display link keeps its target: this one does not keep the canvas.
final class WeakTarget: NSObject {
  weak var canvas: MobileCanvas?
  init(_ canvas: MobileCanvas) { self.canvas = canvas }
  @objc func step(_ link: CADisplayLink) {
    if let canvas { canvas.scrollOn(link) } else { link.invalidate() }
  }
}
/// A check box or a radio button of a document: a switch has no room in one.
final class MobileCheck: UIButton {
  var action: ((Bool) -> Void)?
  var checked = false
  init() {
    super.init(frame: .zero)
    imageView?.contentMode = .scaleAspectFit
    contentHorizontalAlignment = .fill
    contentVerticalAlignment = .fill
    addTarget(self, action: #selector(pressed), for: .touchUpInside)
  }
  required init?(coder: NSCoder) { fatalError() }
  func update(_ props: [String: JSON]) {
    checked = props["checked"]?.boolValue == true
    let radio = props["group"]?.stringValue != nil
    let name =
      radio
      ? (checked ? "largecircle.fill.circle" : "circle")
      : (checked ? "checkmark.square.fill" : "square")
    setImage(UIImage(systemName: name), for: .normal)
    tintColor = checked ? .systemBlue : .systemGray
    accessibilityLabel = props["label"]?.stringValue
    accessibilityTraits = checked ? [.button, .selected] : .button
  }
  /// A finger is larger than the box.
  override func point(inside point: CGPoint, with event: UIEvent?) -> Bool {
    bounds.insetBy(dx: -10, dy: -10).contains(point)
  }
  @objc func pressed() { action?(!checked) }
}
