import CoreGraphics
import CoreText
import Foundation
import ImageIO

/// The images the application sent (`resource`), decoded when first drawn.
public final class SurfaceImages {
    public enum Picture {
        case bitmap(CGImage)
        /// Drawn at any size, in a context whose y goes down.
        case drawing((CGContext, CGRect) -> Void)
    }

    private var data: [String: (mime: String, bytes: Data)] = [:]
    private var pictures: [String: Picture?] = [:]
    /// For the types ImageIO has no decoder for: SVG.
    private let decode: ((String, Data) -> Picture?)?

    public init(decode: ((String, Data) -> Picture?)? = nil) {
        self.decode = decode
    }

    /// nil data: the application draws it no more.
    public func receive(id: String, mime: String?, data bytes: Data?) {
        pictures[id] = nil
        data[id] = bytes.map { (mime ?? "", $0) }
    }

    func picture(_ id: String) -> Picture? {
        if let known = pictures[id] { return known }
        guard let (mime, bytes) = data[id] else { return nil }
        let picture: Picture?
        if let source = CGImageSourceCreateWithData(bytes as CFData, nil), let image = CGImageSourceCreateImageAtIndex(source, 0, [kCGImageSourceShouldCacheImmediately: true] as CFDictionary) {
            picture = .bitmap(image)
        } else {
            picture = decode?(mime, bytes)
        }
        pictures[id] = .some(picture)
        return picture
    }
}

/// An operation of a surface (`drawing` in protocol.json), ready to draw.
public enum SurfaceOp: Sendable, Equatable {
    public enum Gradient: Sendable, Equatable {
        case line(from: CGPoint, to: CGPoint)
        case ellipse(center: CGPoint, radii: CGSize)
    }

    public struct Stop: Sendable, Equatable {
        public var position: Double
        public var color: [Double]
    }

    case fill(CGRect, radii: [Double], color: [Double], caret: Bool)
    case ring(CGRect, radii: [Double], inner: CGRect, innerRadii: [Double], color: [Double])
    case poly([CGPoint], color: [Double])
    case stroke([CGPoint], width: Double, color: [Double], dash: [Double], round: Bool)
    case text(CGPoint, String, FontSpec, color: [Double], rtl: Bool, letterSpacing: Double, wordSpacing: Double)
    case image(String, CGRect, pixelated: Bool)
    case tiles(String, CGRect, tile: CGRect, step: CGSize, columns: Int, rows: Int, pixelated: Bool)
    case gradient(CGRect, Gradient, stops: [Stop])
    case shadow(CGRect, radii: [Double], hole: CGRect, holeRadii: [Double], blur: Double, color: [Double], inset: Bool)
    case clip(CGRect, radii: [Double])
    case transform(CGAffineTransform)
    case opacity(Double)
    case pop

    /// nil for an operation this host does not know, or that does not follow the protocol: not drawn. One
    /// that a `pop` ends is never nil.
    public init?(_ json: JSON) {
        func numbers(_ key: String) -> [Double] { json[key]?.arrayValue?.compactMap(\.doubleValue) ?? [] }
        func box(_ key: String) -> CGRect? {
            let n = numbers(key)
            return n.count == 4 ? CGRect(x: n[0], y: n[1], width: max(0, n[2]), height: max(0, n[3])) : nil
        }
        func radii(_ key: String) -> [Double] {
            let n = numbers(key)
            return n.count == 8 ? n : []
        }
        func color(_ json: JSON?) -> [Double]? {
            guard let c = json?.arrayValue?.compactMap(\.doubleValue), c.count == 4 else { return nil }
            return [c[0] / 255, c[1] / 255, c[2] / 255, c[3]]
        }
        func points(_ key: String) -> [CGPoint] {
            let n = numbers(key)
            return stride(from: 0, to: n.count - 1, by: 2).map { CGPoint(x: n[$0], y: n[$0 + 1]) }
        }
        let pixelated = json["pixelated"]?.boolValue == true
        switch json["o"]?.stringValue {
        case "fill":
            guard let rect = box("rect"), let color = color(json["color"]) else { return nil }
            self = .fill(rect, radii: radii("radii"), color: color, caret: json["caret"]?.boolValue == true)
        case "ring":
            guard let rect = box("rect"), let inner = box("inner"), let color = color(json["color"]) else { return nil }
            self = .ring(rect, radii: radii("radii"), inner: inner, innerRadii: radii("innerRadii"), color: color)
        case "poly":
            guard let color = color(json["color"]) else { return nil }
            self = .poly(points("points"), color: color)
        case "stroke":
            guard let color = color(json["color"]), let width = json["width"]?.doubleValue else { return nil }
            self = .stroke(points("points"), width: width, color: color, dash: numbers("dash"), round: json["round"]?.boolValue == true)
        case "text":
            guard let x = json["x"]?.doubleValue, let y = json["y"]?.doubleValue, let text = json["text"]?.stringValue, let color = color(json["color"]) else { return nil }
            self = .text(CGPoint(x: x, y: y), text, FontSpec(json["font"]), color: color, rtl: json["rtl"]?.boolValue == true,
                         letterSpacing: json["letterSpacing"]?.doubleValue ?? 0, wordSpacing: json["wordSpacing"]?.doubleValue ?? 0)
        case "image":
            guard let id = json["image"]?.stringValue, let rect = box("rect") else { return nil }
            self = .image(id, rect, pixelated: pixelated)
        case "tiles":
            let step = numbers("step")
            let count = json["count"]?.arrayValue?.compactMap(\.intValue) ?? []
            guard let id = json["image"]?.stringValue, let rect = box("rect"), let tile = box("tile"), step.count == 2, count.count == 2 else { return nil }
            self = .tiles(id, rect, tile: tile, step: CGSize(width: step[0], height: step[1]), columns: count[0], rows: count[1], pixelated: pixelated)
        case "gradient":
            let line = numbers("line"), ellipse = numbers("ellipse")
            let stops = (json["stops"]?.arrayValue ?? []).compactMap { stop -> Stop? in
                guard let s = stop.arrayValue, s.count == 2, let position = s[0].doubleValue, let color = color(s[1]) else { return nil }
                return Stop(position: position, color: color)
            }
            guard let rect = box("rect"), stops.count > 1 else { return nil }
            if line.count == 4 {
                self = .gradient(rect, .line(from: CGPoint(x: line[0], y: line[1]), to: CGPoint(x: line[2], y: line[3])), stops: stops)
            } else if ellipse.count == 4 {
                self = .gradient(rect, .ellipse(center: CGPoint(x: ellipse[0], y: ellipse[1]), radii: CGSize(width: ellipse[2], height: ellipse[3])), stops: stops)
            } else {
                return nil
            }
        case "shadow":
            guard let rect = box("rect"), let hole = box("hole"), let color = color(json["color"]) else { return nil }
            self = .shadow(rect, radii: radii("radii"), hole: hole, holeRadii: radii("holeRadii"), blur: json["blur"]?.doubleValue ?? 0, color: color, inset: json["inset"]?.boolValue == true)
        case "clip":
            self = .clip(box("rect") ?? .zero, radii: radii("radii"))
        case "transform":
            let m = numbers("matrix")
            self = .transform(m.count == 6 ? CGAffineTransform(a: m[0], b: m[1], c: m[2], d: m[3], tx: m[4], ty: m[5]) : .identity)
        case "opacity":
            self = .opacity(json["opacity"]?.doubleValue ?? 1)
        case "pop":
            self = .pop
        default:
            return nil
        }
    }
}

/// Draws the operations of a surface in a context whose y goes down, as views' do.
public final class SurfacePainter {
    private struct ShadowKey: Hashable {
        var rect: [Double]
        var radii: [Double]
        var blur: Double
        var color: [Double]
        var inset: Bool
        var hole: [Double]
        var scale: Double
    }

    private let fonts: SurfaceFonts
    private let images: SurfaceImages
    private let space = CGColorSpace(name: CGColorSpace.sRGB)!
    private var shadows: [ShadowKey: CGImage] = [:]

    public init(fonts: SurfaceFonts, images: SurfaceImages) {
        self.fonts = fonts
        self.images = images
    }

    /// - Parameter scale: the pixels of the screen in a point, for blurred shadows.
    public func draw(_ ops: [SurfaceOp], in context: CGContext, scale: Double) {
        context.saveGState()
        defer { context.restoreGState() }
        context.setLineJoin(.miter)
        var layers: [Bool] = []
        for op in ops {
            switch op {
            case let .fill(rect, radii, color, _):
                set(color, context)
                if radii.isEmpty {
                    context.fill(rect)
                } else {
                    context.addPath(Self.path(rect, radii))
                    context.fillPath()
                }
            case let .ring(rect, radii, inner, innerRadii, color):
                set(color, context)
                context.addPath(Self.path(rect, radii))
                context.addPath(Self.path(inner, innerRadii))
                context.fillPath(using: .evenOdd)
            case let .poly(points, color):
                guard points.count > 2 else { continue }
                set(color, context)
                context.addLines(between: points)
                context.closePath()
                context.fillPath()
            case let .stroke(points, width, color, dash, round):
                guard points.count > 1 else { continue }
                context.saveGState()
                context.setStrokeColor(cgColor(color))
                context.setLineWidth(width)
                context.setLineCap(round ? .round : .butt)
                if dash.count == 2, dash[0] + dash[1] > 0 { context.setLineDash(phase: 0, lengths: dash.map { CGFloat($0) }) }
                context.addLines(between: points)
                context.strokePath()
                context.restoreGState()
            case let .text(origin, text, font, color, rtl, letterSpacing, wordSpacing):
                self.text(text, at: origin, font, color, rtl: rtl, letterSpacing: letterSpacing, wordSpacing: wordSpacing, context)
            case let .image(id, rect, pixelated):
                guard let picture = images.picture(id) else { continue }
                context.saveGState()
                context.interpolationQuality = pixelated ? .none : .high
                paint(picture, rect, context)
                context.restoreGState()
            case let .tiles(id, rect, tile, step, columns, rows, pixelated):
                guard let picture = images.picture(id), tile.width > 0, tile.height > 0 else { continue }
                context.saveGState()
                context.clip(to: rect)
                context.interpolationQuality = pixelated ? .none : .high
                let count = Double(columns) * Double(rows)
                if case let .bitmap(image) = picture, count > 64, abs(step.width - tile.width) < 0.01, abs(step.height - tile.height) < 0.01 {
                    flipped(tile, context) { context.draw(image, in: $0, byTiling: true) }
                } else if columns > 0, rows > 0, count <= 65536 {
                    for row in 0..<rows {
                        for column in 0..<columns {
                            paint(picture, tile.offsetBy(dx: Double(column) * step.width, dy: Double(row) * step.height), context)
                        }
                    }
                }
                context.restoreGState()
            case let .gradient(rect, shape, stops):
                self.gradient(rect, shape, stops, context)
            case let .shadow(rect, radii, hole, holeRadii, blur, color, inset):
                shadow(rect, radii, hole, holeRadii, blur, color, inset, context, scale)
            case let .clip(rect, radii):
                context.saveGState()
                layers.append(false)
                if radii.isEmpty {
                    context.clip(to: rect)
                } else {
                    context.addPath(Self.path(rect, radii))
                    context.clip()
                }
            case let .transform(matrix):
                context.saveGState()
                layers.append(false)
                context.concatenate(matrix)
            case let .opacity(opacity):
                context.saveGState()
                layers.append(true)
                context.setAlpha(opacity)
                context.beginTransparencyLayer(auxiliaryInfo: nil)
            case .pop:
                guard let layer = layers.popLast() else { continue }
                if layer { context.endTransparencyLayer() }
                context.restoreGState()
            }
        }
        while let layer = layers.popLast() {
            if layer { context.endTransparencyLayer() }
            context.restoreGState()
        }
    }

    private func cgColor(_ color: [Double]) -> CGColor {
        CGColor(colorSpace: space, components: color.map { CGFloat($0) }) ?? CGColor(gray: 0, alpha: 1)
    }

    private func set(_ color: [Double], _ context: CGContext) {
        context.setFillColor(cgColor(color))
    }

    /// A box with rounded corners: the x and the y radius of the top left, top right, bottom right and bottom left ones.
    static func path(_ rect: CGRect, _ radii: [Double]) -> CGPath {
        guard radii.count == 8 else { return CGPath(rect: rect, transform: nil) }
        let path = CGMutablePath()
        let r = radii.map { CGFloat($0) }
        // How far the control points of a quarter of an ellipse are from its corner
        let k: CGFloat = 1 - 0.552_284_75
        path.move(to: CGPoint(x: rect.minX + r[0], y: rect.minY))
        path.addLine(to: CGPoint(x: rect.maxX - r[2], y: rect.minY))
        path.addCurve(to: CGPoint(x: rect.maxX, y: rect.minY + r[3]), control1: CGPoint(x: rect.maxX - r[2] * k, y: rect.minY), control2: CGPoint(x: rect.maxX, y: rect.minY + r[3] * k))
        path.addLine(to: CGPoint(x: rect.maxX, y: rect.maxY - r[5]))
        path.addCurve(to: CGPoint(x: rect.maxX - r[4], y: rect.maxY), control1: CGPoint(x: rect.maxX, y: rect.maxY - r[5] * k), control2: CGPoint(x: rect.maxX - r[4] * k, y: rect.maxY))
        path.addLine(to: CGPoint(x: rect.minX + r[6], y: rect.maxY))
        path.addCurve(to: CGPoint(x: rect.minX, y: rect.maxY - r[7]), control1: CGPoint(x: rect.minX + r[6] * k, y: rect.maxY), control2: CGPoint(x: rect.minX, y: rect.maxY - r[7] * k))
        path.addLine(to: CGPoint(x: rect.minX, y: rect.minY + r[1]))
        path.addCurve(to: CGPoint(x: rect.minX + r[0], y: rect.minY), control1: CGPoint(x: rect.minX, y: rect.minY + r[1] * k), control2: CGPoint(x: rect.minX + r[0] * k, y: rect.minY))
        path.closeSubpath()
        return path
    }

    private func text(_ text: String, at origin: CGPoint, _ font: FontSpec, _ color: [Double], rtl: Bool, letterSpacing: Double, wordSpacing: Double, _ context: CGContext) {
        set(color, context)
        // CoreText draws upwards
        context.textMatrix = CGAffineTransform(scaleX: 1, y: -1)
        // Each word where the sum of those before puts it, as they were measured; from the right, the first word is last
        let words = text.split(separator: " ", omittingEmptySubsequences: false).map(String.init)
        let space = words.count > 1 ? fonts.width(" ", font) + letterSpacing + wordSpacing : 0
        var x = origin.x
        for word in rtl ? words.reversed() : words {
            if !word.isEmpty {
                let shaped = fonts.shape(word, font, spacing: letterSpacing)
                context.textPosition = CGPoint(x: x, y: origin.y)
                CTLineDraw(shaped.line, context)
                x += shaped.width
            }
            x += space
        }
    }

    /// Runs `body` with y going up, for what CoreGraphics draws that way, and the box there.
    private func flipped(_ rect: CGRect, _ context: CGContext, _ body: (CGRect) -> Void) {
        context.saveGState()
        context.translateBy(x: rect.minX, y: rect.maxY)
        context.scaleBy(x: 1, y: -1)
        body(CGRect(x: 0, y: 0, width: rect.width, height: rect.height))
        context.restoreGState()
    }

    private func paint(_ picture: SurfaceImages.Picture, _ rect: CGRect, _ context: CGContext) {
        switch picture {
        case let .bitmap(image): flipped(rect, context) { context.draw(image, in: $0) }
        case let .drawing(draw): draw(context, rect)
        }
    }

    private func gradient(_ rect: CGRect, _ shape: SurfaceOp.Gradient, _ stops: [SurfaceOp.Stop], _ context: CGContext) {
        guard let gradient = CGGradient(colorSpace: space, colorComponents: stops.flatMap { $0.color.map { CGFloat($0) } }, locations: stops.map { CGFloat($0.position) }, count: stops.count) else { return }
        context.saveGState()
        context.clip(to: rect)
        let beyond: CGGradientDrawingOptions = [.drawsBeforeStartLocation, .drawsAfterEndLocation]
        switch shape {
        case let .line(from, to):
            context.drawLinearGradient(gradient, start: from, end: to, options: beyond)
        case let .ellipse(center, radii):
            if radii.width > 0, radii.height > 0 {
                context.translateBy(x: center.x, y: center.y)
                context.scaleBy(x: 1, y: radii.height / radii.width)
                context.drawRadialGradient(gradient, startCenter: .zero, startRadius: 0, endCenter: .zero, endRadius: radii.width, options: beyond)
            }
        }
        context.restoreGState()
    }

    /// Outside `hole`, or with `inset`, inside it.
    private func shadow(_ rect: CGRect, _ radii: [Double], _ hole: CGRect, _ holeRadii: [Double], _ blur: Double, _ color: [Double], _ inset: Bool, _ context: CGContext, _ scale: Double) {
        let reach = blur * 1.5 + 1
        let outer = inset ? hole : rect.insetBy(dx: -reach, dy: -reach)
        guard outer.width > 0, outer.height > 0 else { return }
        context.saveGState()
        defer { context.restoreGState() }
        context.addPath(Self.path(hole, holeRadii))
        if inset {
            context.clip()
        } else {
            context.addRect(outer.union(hole).insetBy(dx: -1, dy: -1))
            context.clip(using: .evenOdd)
        }
        if blur <= 0 {
            set(color, context)
            context.addPath(Self.path(rect, radii))
            if inset {
                context.addRect(hole.union(rect).insetBy(dx: -1, dy: -1))
                context.fillPath(using: .evenOdd)
            } else {
                context.fillPath()
            }
            return
        }
        // Blurred once in an image of its own: the shadow of a context neither scales nor turns with it
        let key = ShadowKey(rect: [rect.minX - outer.minX, rect.minY - outer.minY, rect.width, rect.height], radii: radii, blur: blur, color: color, inset: inset, hole: [outer.width, outer.height], scale: scale)
        guard let image = shadows[key] ?? blurred(rect.offsetBy(dx: -outer.minX, dy: -outer.minY), radii, outer.size, blur, color, inset, scale) else { return }
        if shadows.count > 64 { shadows.removeAll() }
        shadows[key] = image
        flipped(outer, context) { context.draw(image, in: $0) }
    }

    private func blurred(_ rect: CGRect, _ radii: [Double], _ size: CGSize, _ blur: Double, _ color: [Double], _ inset: Bool, _ scale: Double) -> CGImage? {
        let wide = (size.width * scale).rounded(.up), high = (size.height * scale).rounded(.up)
        // Of a size a screen shows, checked before it is a whole number: the application sends the part in sight
        guard wide.isFinite, high.isFinite, wide > 0, high > 0, wide * high <= 64_000_000 else { return nil }
        let width = Int(wide), height = Int(high)
        guard let context = CGContext(data: nil, width: width, height: height, bitsPerComponent: 8, bytesPerRow: 0, space: space, bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue) else { return nil }
        // The shape is drawn out of the image, its shadow in it
        let away = Double(width) + 10 * blur * scale + 100
        context.setShadow(offset: CGSize(width: away, height: 0), blur: blur * scale, color: cgColor(color))
        context.translateBy(x: -away, y: Double(height))
        context.scaleBy(x: scale, y: -scale)
        context.setFillColor(CGColor(gray: 0, alpha: 1))
        context.addPath(Self.path(rect, radii))
        if inset {
            context.addRect(CGRect(origin: .zero, size: size).union(rect).insetBy(dx: -3 * blur - 2, dy: -3 * blur - 2))
            context.fillPath(using: .evenOdd)
        } else {
            context.fillPath()
        }
        return context.makeImage()
    }
}
