import AppKit
import MediaPlayer

/// Publishes what Musca plays to macOS and passes media keys and Control Centre buttons back.
@MainActor
final class NowPlaying {
    /// (action name of the web Media Session API, seek time in seconds)
    var onAction: ((String, Double?) -> Void)?

    /// (original cover address, square JPEG)
    var onArtwork: ((String, Data) -> Void)?

    private let center = MPNowPlayingInfoCenter.default()
    private var info: [String: Any] = [:]
    private var artworkURL = ""
    private var playing = false
    private var activity: NSObjectProtocol?

    init() {
        let remote = MPRemoteCommandCenter.shared()
        func bind(_ command: MPRemoteCommand, _ action: String?) {
            command.isEnabled = true
            command.addTarget { [weak self] _ in
                Task { @MainActor in
                    guard let self else { return }
                    self.onAction?(action ?? (self.playing ? "pause" : "play"), nil)
                }
                return .success
            }
        }
        bind(remote.playCommand, "play")
        bind(remote.pauseCommand, "pause")
        bind(remote.togglePlayPauseCommand, nil)
        bind(remote.nextTrackCommand, "nexttrack")
        bind(remote.previousTrackCommand, "previoustrack")
        remote.changePlaybackPositionCommand.addTarget { [weak self] event in
            guard let time = (event as? MPChangePlaybackPositionCommandEvent)?.positionTime else { return .commandFailed }
            Task { @MainActor in self?.onAction?("seekto", time) }
            return .success
        }
    }

    func handle(_ message: [String: Any]) {
        switch message["type"] as? String {
        case "metadata":
            info = [
                MPMediaItemPropertyTitle: message["title"] as? String ?? "",
                MPMediaItemPropertyArtist: message["artist"] as? String ?? "",
                MPMediaItemPropertyAlbumTitle: message["album"] as? String ?? "",
                MPNowPlayingInfoPropertyMediaType: MPNowPlayingInfoMediaType.audio.rawValue,
                MPNowPlayingInfoPropertyElapsedPlaybackTime: 0.0,
            ]
            loadArtwork(message["artwork"] as? String ?? "")
        case "position":
            info[MPNowPlayingInfoPropertyElapsedPlaybackTime] = message["position"] as? Double ?? 0
            info[MPMediaItemPropertyPlaybackDuration] = message["duration"] as? Double ?? 0
        case "state":
            playing = (message["state"] as? String) == "playing"
            keepAwake(playing)
        default:
            return
        }
        publish()
    }

    /// The page went away (reload, sign-out): stop claiming the media keys.
    func clear() {
        info = [:]
        artworkURL = ""
        playing = false
        keepAwake(false)
        center.nowPlayingInfo = nil
        center.playbackState = .stopped
    }

    private func publish() {
        guard info[MPMediaItemPropertyTitle] != nil else { return }
        info[MPNowPlayingInfoPropertyPlaybackRate] = playing ? 1.0 : 0.0
        info[MPNowPlayingInfoPropertyDefaultPlaybackRate] = 1.0
        center.nowPlayingInfo = info
        center.playbackState = playing ? .playing : .paused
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
                  let image = Self.square(data, letterboxed: address.contains("ytimg.com")),
                  artworkURL == address else { return }
            // MediaPlayer calls this from its own thread, so it must not belong to the main actor.
            nonisolated(unsafe) let cover = image
            let provider: @Sendable (CGSize) -> NSImage = { _ in cover }
            info[MPMediaItemPropertyArtwork] = MPMediaItemArtwork(boundsSize: image.size, requestHandler: provider)
            publish()
            if let tiff = image.tiffRepresentation,
               let jpeg = NSBitmapImageRep(data: tiff)?.representation(using: .jpeg, properties: [.compressionFactor: 0.85]) {
                onArtwork?(address, jpeg)
            }
        }
    }

    /// Centre square of the cover. YouTube's 4:3 thumbnails have black bars above and below a 16:9 picture.
    private static func square(_ data: Data, letterboxed: Bool) -> NSImage? {
        guard let cg = NSBitmapImageRep(data: data)?.cgImage else { return nil }
        let w = CGFloat(cg.width), h = CGFloat(cg.height)
        let side = letterboxed ? min(h, w * 9 / 16) : min(w, h)
        guard let crop = cg.cropping(to: CGRect(x: (w - side) / 2, y: (h - side) / 2, width: side, height: side)) else { return nil }
        return NSImage(cgImage: crop, size: NSSize(width: side, height: side))
    }
}
