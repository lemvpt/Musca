// Turns icon.png (a full square) into Resources/AppIcon.icns with the standard Mac icon outline.
// Usage: swift make-icon.swift
import AppKit
import SwiftUI

guard let source = NSImage(contentsOfFile: "icon.png")?.cgImage(forProposedRect: nil, context: nil, hints: nil) else { fatalError("icon.png not found") }
let set = FileManager.default.temporaryDirectory.appendingPathComponent("Musca-\(ProcessInfo.processInfo.processIdentifier).iconset")
try FileManager.default.createDirectory(at: set, withIntermediateDirectories: true)
defer { try? FileManager.default.removeItem(at: set) }

func write(_ pixels: Int, _ name: String) throws {
    let ctx = CGContext(data: nil, width: pixels, height: pixels, bitsPerComponent: 8, bytesPerRow: 0,
                        space: CGColorSpace(name: CGColorSpace.sRGB)!, bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)!
    ctx.interpolationQuality = .high
    ctx.scaleBy(x: CGFloat(pixels) / 1024, y: CGFloat(pixels) / 1024)
    // Apple's template: an 824 pt rounded square, centred on a 1024 pt canvas.
    let body = CGRect(x: 100, y: 100, width: 824, height: 824)
    ctx.addPath(RoundedRectangle(cornerRadius: 185.4, style: .continuous).path(in: body).cgPath)
    ctx.clip()
    ctx.draw(source, in: body)
    try NSBitmapImageRep(cgImage: ctx.makeImage()!).representation(using: .png, properties: [:])!
        .write(to: set.appendingPathComponent(name))
}
for size in [16, 32, 128, 256, 512] {
    try write(size, "icon_\(size)x\(size).png")
    try write(size * 2, "icon_\(size)x\(size)@2x.png")
}
let tool = try Process.run(URL(fileURLWithPath: "/usr/bin/iconutil"), arguments: ["-c", "icns", set.path, "-o", "Resources/AppIcon.icns"])
tool.waitUntilExit()
print(tool.terminationStatus == 0 ? "Wrote Resources/AppIcon.icns" : "iconutil failed")
