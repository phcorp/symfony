import CoreGraphics
import Foundation
import ImageIO
import XCTest
@testable import GuiHostCore

/// What a surface draws, read back from the pixels of an image.
final class SurfaceTests: XCTestCase {
    private let fonts = SurfaceFonts()

    /// Draws operations as protocol.json has them on white, at two pixels a point.
    private func draw(_ json: String, images: SurfaceImages = SurfaceImages(), width: Int = 100, height: Int = 60) throws -> (Double, Double) -> [Int] {
        let ops = try XCTUnwrap(JSON.parse(Data(json.utf8)).arrayValue).map { try XCTUnwrap(SurfaceOp($0), "\($0)") }
        let context = try XCTUnwrap(CGContext(data: nil, width: width * 2, height: height * 2, bitsPerComponent: 8, bytesPerRow: width * 8, space: CGColorSpace(name: CGColorSpace.sRGB)!, bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue))
        context.setFillColor(CGColor(srgbRed: 1, green: 1, blue: 1, alpha: 1))
        context.fill(CGRect(x: 0, y: 0, width: width * 2, height: height * 2))
        context.translateBy(x: 0, y: CGFloat(height * 2))
        context.scaleBy(x: 2, y: -2)
        SurfacePainter(fonts: fonts, images: images).draw(ops, in: context, scale: 2)
        let data = try XCTUnwrap(context.data).assumingMemoryBound(to: UInt8.self)
        let bytes = Array(UnsafeBufferPointer(start: data, count: width * 8 * height * 2))
        return { x, y in
            let at = Int(y * 2) * width * 8 + Int(x * 2) * 4
            return bytes[at..<at + 3].map(Int.init)
        }
    }

    func testEveryOperationOfTheContractIsDrawn() throws {
        let message = try Fixtures.message(named: "patch-surface")
        let ops = try XCTUnwrap(message["ops"]?.arrayValue?.first?["props"]?["ops"]?.arrayValue)
        for op in ops { XCTAssertNotNil(SurfaceOp(op), "\(op)") }
        XCTAssertNil(SurfaceOp(["o": "blur"]), "One of a later version is left out")
    }

    func testRoundedBoxesKeepTheirCornersClear() throws {
        let pixel = try draw(#"[{"o":"fill","rect":[10,10,40,40],"radii":[12,12,0,0,12,12,0,0],"color":[255,0,0,1]}]"#)
        XCTAssertEqual(pixel(11, 11), [255, 255, 255], "Top left, round")
        XCTAssertEqual(pixel(48.5, 10.5), [255, 0, 0], "Top right, square")
        XCTAssertEqual(pixel(48.5, 48.5), [255, 255, 255], "Bottom right, round")
        XCTAssertEqual(pixel(10.5, 48.5), [255, 0, 0], "Bottom left, square")
    }

    func testClipsTransformsAndOpacityEndAtTheirPop() throws {
        let pixel = try draw("""
            [{"o":"clip","rect":[0,0,10,60]},{"o":"fill","rect":[0,0,100,10],"color":[0,0,255,1]},{"o":"pop"},
             {"o":"transform","matrix":[1,0,0,1,50,0]},{"o":"opacity","opacity":0.5},{"o":"fill","rect":[0,0,10,10],"color":[0,0,0,1]},{"o":"fill","rect":[0,0,10,10],"color":[0,0,0,1]},{"o":"pop"},{"o":"pop"},
             {"o":"fill","rect":[0,20,10,10],"color":[0,128,0,1]}]
            """)
        XCTAssertEqual(pixel(5, 5), [0, 0, 255])
        XCTAssertEqual(pixel(15, 5), [255, 255, 255], "Clipped")
        XCTAssertEqual(pixel(55, 5)[0], 128, accuracy: 2, "Both boxes are translucent together, not one over the other")
        XCTAssertEqual(pixel(5, 25), [0, 128, 0], "Neither moved nor translucent")
    }

    func testGradientsGoOnPastTheirEnds() throws {
        let pixel = try draw(#"[{"o":"gradient","rect":[0,0,100,60],"line":[40,0,60,0],"stops":[[0,[255,0,0,1]],[1,[0,0,255,1]]]}]"#)
        XCTAssertEqual(pixel(5, 30), [255, 0, 0])
        XCTAssertEqual(pixel(95, 30), [0, 0, 255])
        XCTAssertEqual(pixel(50, 30)[0], 128, accuracy: 6)
    }

    func testAShadowLeavesItsHoleClear() throws {
        let shadow = { (inset: Bool) in
            #"[{"o":"shadow","rect":[30,20,40,20],"hole":[30,20,40,20],"blur":8,"color":[0,0,0,1],"inset":\#(inset)}]"#
        }
        let outer = try draw(shadow(false))
        XCTAssertEqual(outer(50, 30), [255, 255, 255], "In the hole")
        XCTAssertLessThan(outer(50, 41)[0], 200, "Under the box")
        XCTAssertEqual(outer(50, 58), [255, 255, 255], "Past its blur")
        let inner = try draw(shadow(true))
        XCTAssertEqual(inner(50, 42), [255, 255, 255], "Out of the box")
        XCTAssertLessThan(inner(50, 20.5)[0], 200, "At its edge")
    }

    /// Sizes are the page's to choose: none is past what an integer holds.
    func testAShadowOfAnySizeIsDrawnOrLeftOut() throws {
        let pixel = try draw(#"[{"o":"shadow","rect":[0,0,1e15,1e15],"hole":[0,0,1,1],"blur":1e12,"color":[0,0,0,1]},{"o":"shadow","rect":[0,0,9e300,9e300],"hole":[0,0,9e300,9e300],"blur":5,"color":[0,0,0,1],"inset":true},{"o":"fill","rect":[0,0,10,10],"color":[255,0,0,1]}]"#)
        XCTAssertEqual(pixel(5, 5), [255, 0, 0])
    }

    func testImagesAreUpright() throws {
        // Red over blue
        let context = try XCTUnwrap(CGContext(data: nil, width: 2, height: 2, bitsPerComponent: 8, bytesPerRow: 8, space: CGColorSpace(name: CGColorSpace.sRGB)!, bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue))
        context.setFillColor(CGColor(srgbRed: 0, green: 0, blue: 1, alpha: 1))
        context.fill(CGRect(x: 0, y: 0, width: 2, height: 1))
        context.setFillColor(CGColor(srgbRed: 1, green: 0, blue: 0, alpha: 1))
        context.fill(CGRect(x: 0, y: 1, width: 2, height: 1))
        let png = NSMutableData()
        let destination = try XCTUnwrap(CGImageDestinationCreateWithData(png, "public.png" as CFString, 1, nil))
        CGImageDestinationAddImage(destination, try XCTUnwrap(context.makeImage()), nil)
        XCTAssertTrue(CGImageDestinationFinalize(destination))
        let images = SurfaceImages()
        images.receive(id: "a", mime: "image/png", data: png as Data)
        let pixel = try draw(#"[{"o":"image","image":"a","rect":[0,0,20,20],"pixelated":true},{"o":"tiles","image":"a","rect":[40,0,40,20],"tile":[40,0,10,10],"step":[10,10],"count":[4,2],"pixelated":true}]"#, images: images)
        XCTAssertEqual(pixel(10, 5), [255, 0, 0])
        XCTAssertEqual(pixel(10, 15), [0, 0, 255])
        XCTAssertEqual(pixel(75, 12), [255, 0, 0], "The second row of tiles")
        XCTAssertEqual(pixel(75, 18), [0, 0, 255])
    }

    /// Lines are laid out with what `measure` answers: the ink must be as wide.
    func testTextIsAsWideAsMeasured() throws {
        for family in ["serif", "sans-serif", "monospace", "system-ui"] {
            for rtl in [false, true] {
                let font = FontSpec(families: [family], size: 20)
                let words = rtl ? ["שלום", "עולם"] : ["Hllll", "lllH"]
                let width = words.map { fonts.width($0, font) }.reduce(0, +) + fonts.width(" ", font)
                let pixel = try draw(#"[{"o":"text","x":10,"y":40,"text":"\#(words.joined(separator: " "))","font":{"family":["\#(family)"],"size":20,"weight":400},"color":[0,0,0,1],"rtl":\#(rtl)}]"#, width: 200)
                let ink = stride(from: 0.0, to: 200, by: 0.5).filter { x in stride(from: 10.0, to: 55, by: 0.5).contains { pixel(x, $0)[0] < 128 } }
                XCTAssertEqual(try XCTUnwrap(ink.first), 10, accuracy: 3, "\(family) \(rtl)")
                XCTAssertEqual(try XCTUnwrap(ink.last), 10 + width, accuracy: 3, "\(family) \(rtl)")
            }
        }
    }

    func testFontsFollowWeightAndStyle() {
        let width = { (weight: Double, italic: Bool) in self.fonts.width("Hamburgefonts", FontSpec(families: ["No Such Font", "sans-serif"], size: 20, weight: weight, italic: italic)) }
        XCTAssertGreaterThan(width(700, false), width(400, false))
        XCTAssertEqual(width(400, false), width(300, false), accuracy: 12)
        XCTAssertEqual(SurfaceFonts.trait(of: 450), 0.115, accuracy: 0.001)
        XCTAssertLessThan(fonts.width("abc", FontSpec(families: ["serif"], size: 20, smallCaps: true)), fonts.width("ABC", FontSpec(families: ["serif"], size: 20)))
    }
}
