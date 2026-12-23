// swift-tools-version: 6.0
import PackageDescription

let package = Package(
    name: "Musca",
    platforms: [.macOS(.v14)],
    targets: [.executableTarget(name: "Musca", path: "Sources/Musca")],
    swiftLanguageModes: [.v5]
)
