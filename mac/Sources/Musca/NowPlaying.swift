import AppKit

/// Prepares covers for the Now Playing entry and keeps the app awake while music plays.
/// The entry itself, and its buttons, belong to WebKit (see embed.js): publishing one here too shows Musca twice.
@MainActor
final class NowPlaying {
    /// (original cover address, square JPEG)
    var onArtwork: ((String, Data) -> Void)?

    private var artworkURL = ""
    private var activity: NSObjectProtocol?

    func handle(_ message: [String: Any]) {
        switch message["type"] as? String {
        case "metadata": loadArtwork(message["artwork"] as? String ?? "")
        case "state": keepAwake(message["state"] as? String == "playing")
        default: break
        }
    }

    /// The page went away (reload, sign-out).
    func clear() {
        artworkURL = ""
        keepAwake(false)
    }

    /// Stops App Nap from slowing the page down while music plays with the window closed.
    private func keepAwake(_ on: Bool) {
        if on, activity == nil {
            activity = ProcessInfo.processInfo.beginActivity(options: .userInitiatedAllowingIdleSystemSleep, reason: "Playing music")
        } else if !on, let current = activity {
            ProcessInfo.processInfo.endActivity(current)
            activity = nil
        }
    }

    private func loadArtwork(_ address: String) {
        artworkURL = address
        guard let url = URL(string: address), url.scheme == "https" else { return }
        Task {
            guard let (data, _) = try? await URLSession.shared.data(from: url),
                  let jpeg = Self.square(data, letterboxed: address.contains("ytimg.com")),
                  artworkURL == address else { return }
            onArtwork?(address, jpeg)
        }
    }

    /// Centre square of the cover. YouTube's 4:3 thumbnails have black bars above and below a 16:9 picture.
    private static func square(_ data: Data, letterboxed: Bool) -> Data? {
        guard let cg = NSBitmapImageRep(data: data)?.cgImage else { return nil }
        let w = CGFloat(cg.width), h = CGFloat(cg.height)
        let side = letterboxed ? min(h, w * 9 / 16) : min(w, h)
        guard let crop = cg.cropping(to: CGRect(x: (w - side) / 2, y: (h - side) / 2, width: side, height: side)) else { return nil }
        return NSBitmapImageRep(cgImage: crop).representation(using: .jpeg, properties: [.compressionFactor: 0.85])
    }
}
