import CoreText
import Foundation

/// A font as the application asks for it (`font`).
public struct FontSpec: Sendable, Hashable {
    public var families: [String]
    public var size: Double
    public var weight: Double
    public var italic: Bool
    public var smallCaps: Bool

    public init(families: [String], size: Double, weight: Double = 400, italic: Bool = false, smallCaps: Bool = false) {
        self.families = families
        self.size = size
        self.weight = weight
        self.italic = italic
        self.smallCaps = smallCaps
    }

    public init(_ json: JSON?) {
        self.init(
            families: json?["family"]?.arrayValue?.compactMap(\.stringValue) ?? [], size: max(1, json?["size"]?.doubleValue ?? 16),
            weight: json?["weight"]?.doubleValue ?? 400, italic: json?["italic"]?.boolValue == true, smallCaps: json?["smallCaps"]?.boolValue == true
        )
    }

    public var json: JSON {
        var o: [String: JSON] = ["family": .array(families.map(JSON.string)), "size": .double(size), "weight": .double(weight)]
        if italic { o["italic"] = true }
        if smallCaps { o["smallCaps"] = true }
        return .object(o)
    }
}

/// The metrics of a font, in points.
public struct FontMetrics: Sendable, Equatable {
    public var ascent: Double
    public var descent: Double
    public var lineGap: Double
    public var capHeight: Double
}

/// The fonts of surfaces, and their words: what `measure` answers is the width of what `text` draws, as
/// both come from here. Words are shaped alone, like the application asks for them.
public final class SurfaceFonts {
    private struct Word: Hashable {
        var font: FontSpec
        var text: String
        var spacing: Double
    }

    struct Shaped {
        var line: CTLine
        var width: Double
    }

    private var fonts: [FontSpec: CTFont] = [:]
    private var words: [Word: Shaped] = [:]
    private var families: [String: [CTFontDescriptor]] = [:]

    public init() {}

    public func font(_ spec: FontSpec) -> CTFont {
        if let font = fonts[spec] { return font }
        let font = make(spec)
        fonts[spec] = font
        return font
    }

    public func metrics(_ spec: FontSpec) -> FontMetrics {
        let font = font(spec)
        var ascent = Double(CTFontGetAscent(font))
        let descent = Double(CTFontGetDescent(font))
        // Like browsers on macOS: these three are drawn tighter than the fonts of other systems they stand for
        if ["Times", "Helvetica", "Courier"].contains(CTFontCopyFamilyName(font) as String) {
            ascent += ((ascent + descent) * 0.15 + 0.5).rounded(.down)
        }
        return FontMetrics(ascent: ascent, descent: descent, lineGap: Double(CTFontGetLeading(font)), capHeight: Double(CTFontGetCapHeight(font)))
    }

    /// The advance of a text, without letter spacing.
    public func width(_ text: String, _ spec: FontSpec) -> Double {
        shape(text, spec).width
    }

    func shape(_ text: String, _ spec: FontSpec, spacing: Double = 0) -> Shaped {
        let key = Word(font: spec, text: text, spacing: spacing)
        if let word = words[key] { return word }
        // A document has some thousands of them: this is for one that changes all the time
        if words.count > 50_000 { words.removeAll() }
        let line = CTLineCreateWithAttributedString(attributed(text, spec, spacing: spacing))
        let shaped = Shaped(line: line, width: CTLineGetTypographicBounds(line, nil, nil, nil))
        words[key] = shaped
        return shaped
    }

    private func attributed(_ text: String, _ spec: FontSpec, spacing: Double) -> CFAttributedString {
        var attributes: [CFString: Any] = [kCTFontAttributeName: font(spec), kCTForegroundColorFromContextAttributeName: true]
        if spacing != 0 {
            attributes[kCTKernAttributeName] = spacing
            attributes[kCTLigatureAttributeName] = 0
        }
        guard spec.smallCaps else { return CFAttributedStringCreate(nil, text as CFString, attributes as CFDictionary) }
        // Small capitals: those of lowercase letters, at 70%
        let out = NSMutableAttributedString()
        var small = spec
        small.smallCaps = false
        small.size *= 0.7
        var smallAttributes = attributes
        smallAttributes[kCTFontAttributeName] = font(small)
        for character in text {
            let upper = character.uppercased()
            let lower = character.isLowercase && upper != String(character)
            out.append(CFAttributedStringCreate(nil, (lower ? upper : String(character)) as CFString, (lower ? smallAttributes : attributes) as CFDictionary))
        }
        return out
    }

    private func make(_ spec: FontSpec) -> CTFont {
        for family in spec.families {
            switch family.lowercased() {
            case "system-ui", "-apple-system", "blinkmacsystemfont", "ui-sans-serif":
                return system(spec)
            case "sans-serif":
                return named("Helvetica", spec) ?? system(spec)
            case "serif", "ui-serif":
                return named("Times", spec) ?? named("Times New Roman", spec) ?? system(spec)
            case "monospace", "ui-monospace":
                return named("Menlo", spec) ?? named("Courier", spec) ?? system(spec)
            default:
                if let font = named(family, spec) { return font }
            }
        }
        return named("Times", spec) ?? named("Times New Roman", spec) ?? system(spec)
    }

    private func system(_ spec: FontSpec) -> CTFont {
        let base = CTFontCreateUIFontForLanguage(.system, spec.size, nil) ?? CTFontCreateWithName("Helvetica" as CFString, spec.size, nil)
        var traits: [CFString: Any] = [kCTFontWeightTrait: Self.trait(of: spec.weight)]
        if spec.italic { traits[kCTFontSymbolicTrait] = CTFontSymbolicTraits.traitItalic.rawValue }
        let descriptor = CTFontDescriptorCreateCopyWithAttributes(CTFontCopyFontDescriptor(base), [kCTFontTraitsAttribute: traits] as CFDictionary)
        return CTFontCreateWithFontDescriptor(descriptor, spec.size, nil)
    }

    /// The face of an installed family whose weight, width and slant are the closest; nil when there is no such family.
    private func named(_ family: String, _ spec: FontSpec) -> CTFont? {
        let faces: [CTFontDescriptor]
        if let known = families[family] {
            faces = known
        } else {
            let wanted = CTFontDescriptorCreateWithAttributes([kCTFontFamilyNameAttribute: family] as CFDictionary)
            faces = CTFontDescriptorCreateMatchingFontDescriptors(wanted, NSSet(object: kCTFontFamilyNameAttribute) as CFSet) as? [CTFontDescriptor] ?? []
            families[family] = faces
        }
        let weight = Self.trait(of: spec.weight)
        var best: (score: Double, descriptor: CTFontDescriptor, italic: Bool)?
        for face in faces {
            let traits = CTFontDescriptorCopyAttribute(face, kCTFontTraitsAttribute) as? [CFString: Any] ?? [:]
            let number = { (name: CFString) in (traits[name] as? NSNumber)?.doubleValue ?? 0 }
            let symbolic = CTFontSymbolicTraits(rawValue: (traits[kCTFontSymbolicTrait] as? NSNumber)?.uint32Value ?? 0)
            let italic = symbolic.contains(.traitItalic) || number(kCTFontSlantTrait) != 0
            let score = abs(number(kCTFontWeightTrait) - weight) + (italic == spec.italic ? 0 : 4) + 2 * abs(number(kCTFontWidthTrait))
            if best.map({ score < $0.score }) ?? true { best = (score, face, italic) }
        }
        guard let best else { return nil }
        // No italic face: the upright one, slanted
        var slant = CGAffineTransform(a: 1, b: 0, c: 0.2, d: 1, tx: 0, ty: 0)
        return CTFontCreateWithFontDescriptor(best.descriptor, spec.size, spec.italic && !best.italic ? withUnsafePointer(to: &slant) { $0 } : nil)
    }

    /// CSS's 1 to 1000 as a weight of CoreText, from -1 to 1.
    static func trait(of weight: Double) -> Double {
        let stops = [(100.0, -0.8), (200, -0.6), (300, -0.4), (400, 0), (500, 0.23), (600, 0.3), (700, 0.4), (800, 0.56), (900, 0.62)]
        guard weight > stops[0].0 else { return stops[0].1 }
        for (low, high) in zip(stops, stops.dropFirst()) where weight <= high.0 {
            return low.1 + (high.1 - low.1) * (weight - low.0) / (high.0 - low.0)
        }
        return stops[stops.count - 1].1
    }
}
