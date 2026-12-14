// swift-tools-version:6.0
import PackageDescription

let package = Package(
    name: "GuiHost",
    platforms: [.macOS(.v13)],
    products: [
        .executable(name: "GuiHost", targets: ["GuiHost"]),
    ],
    targets: [
        // No AppKit: everything here is tested by `swift test` against contract/fixtures.
        .target(name: "GuiHostCore"),
        .executableTarget(name: "GuiHost", dependencies: ["GuiHostCore"]),
        .testTarget(name: "GuiHostCoreTests", dependencies: ["GuiHostCore"]),
    ],
    swiftLanguageModes: [.v6]
)
