import AppKit
import WebKit

@MainActor
final class AppDelegate: NSObject, NSApplicationDelegate, NSWindowDelegate {
    private var window: NSWindow!
    private(set) var web: WebController!

    func applicationDidFinishLaunching(_ notification: Notification) {
        buildMenu()
        web = WebController()
        window = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 1180, height: 800),
                          styleMask: [.titled, .closable, .miniaturizable, .resizable], backing: .buffered, defer: false)
        window.title = "Musca"
        window.titlebarAppearsTransparent = true
        window.titleVisibility = .hidden
        window.appearance = NSAppearance(named: .darkAqua)
        window.backgroundColor = NSColor(srgbRed: 0.055, green: 0.055, blue: 0.055, alpha: 1)
        window.minSize = NSSize(width: 380, height: 560)
        window.isReleasedWhenClosed = false
        window.delegate = self
        window.contentView = web.view
        window.center()
        window.setFrameAutosaveName("Main")
        window.makeKeyAndOrderFront(nil)
        NSApp.activate()
        if let url = Settings.server ?? askForServer() { web.open(url) }
        #if DEBUG
        DebugConsole.start(web: web, window: window)
        #endif
    }

    // Closing the window keeps the music playing; clicking the Dock icon brings it back.
    func applicationShouldTerminateAfterLastWindowClosed(_ sender: NSApplication) -> Bool { false }
    func applicationShouldHandleReopen(_ sender: NSApplication, hasVisibleWindows: Bool) -> Bool {
        window.makeKeyAndOrderFront(nil)
        return true
    }

    func application(_ application: NSApplication, open urls: [URL]) {
        guard let web else { return }
        urls.forEach(web.finishSignIn)
        window.makeKeyAndOrderFront(nil)
        NSApp.activate()
    }

    private func askForServer() -> URL? {
        let field = NSTextField(frame: NSRect(x: 0, y: 0, width: 300, height: 24))
        field.placeholderString = "https://example.com/musca/"
        field.stringValue = Settings.server?.absoluteString ?? ""
        let alert = NSAlert()
        alert.messageText = "Musca server address"
        alert.informativeText = "Enter the address you use to open Musca in a browser."
        alert.accessoryView = field
        alert.addButton(withTitle: "Connect")
        alert.addButton(withTitle: "Cancel")
        alert.window.initialFirstResponder = field
        while alert.runModal() == .alertFirstButtonReturn {
            if let url = Settings.normalize(field.stringValue) {
                Settings.server = url
                return url
            }
            alert.informativeText = "That isn't a valid address. It should look like https://example.com/musca/"
        }
        return nil
    }

    @objc private func changeServer() { if let url = askForServer() { web.open(url) } }
    @objc private func reload() { web.view.reload() }
    @objc private func showWindow() { window.makeKeyAndOrderFront(nil) }
    @objc private func playPause() { web.perform(web.isPlaying ? "pause" : "play") }
    @objc private func nextTrack() { web.perform("nexttrack") }
    @objc private func previousTrack() { web.perform("previoustrack") }

    private func item(_ title: String, _ action: Selector?, _ key: String = "", target: AnyObject? = nil) -> NSMenuItem {
        let item = NSMenuItem(title: title, action: action, keyEquivalent: key)
        item.target = target
        return item
    }

    private func buildMenu() {
        func menu(_ title: String, _ items: [NSMenuItem]) -> NSMenuItem {
            let holder = NSMenuItem()
            holder.submenu = NSMenu(title: title)
            items.forEach { holder.submenu!.addItem($0) }
            return holder
        }
        let bar = NSMenu()
        bar.addItem(menu("Musca", [
            item("About Musca", #selector(NSApplication.orderFrontStandardAboutPanel(_:))),
            .separator(),
            item("Change Server…", #selector(changeServer), ",", target: self),
            .separator(),
            item("Hide Musca", #selector(NSApplication.hide(_:)), "h"),
            item("Quit Musca", #selector(NSApplication.terminate(_:)), "q"),
        ]))
        bar.addItem(menu("Edit", [
            item("Undo", Selector(("undo:")), "z"), item("Redo", Selector(("redo:")), "Z"), .separator(),
            item("Cut", #selector(NSText.cut(_:)), "x"), item("Copy", #selector(NSText.copy(_:)), "c"),
            item("Paste", #selector(NSText.paste(_:)), "v"), item("Select All", #selector(NSText.selectAll(_:)), "a"),
        ]))
        bar.addItem(menu("View", [item("Reload", #selector(reload), "r", target: self)]))
        bar.addItem(menu("Playback", playbackItems()))
        let windows = menu("Window", [
            item("Close", #selector(NSWindow.performClose(_:)), "w"),
            item("Minimize", #selector(NSWindow.performMiniaturize(_:)), "m"),
            item("Musca", #selector(showWindow), "0", target: self),
        ])
        bar.addItem(windows)
        NSApp.windowsMenu = windows.submenu
        NSApp.mainMenu = bar
    }

    private func playbackItems() -> [NSMenuItem] {
        [item("Play / Pause", #selector(playPause), "p", target: self),
         item("Next", #selector(nextTrack), "\u{F703}", target: self),
         item("Previous", #selector(previousTrack), "\u{F702}", target: self)]
    }

    func applicationDockMenu(_ sender: NSApplication) -> NSMenu? {
        let menu = NSMenu()
        playbackItems().forEach { $0.keyEquivalent = ""; menu.addItem($0) }
        return menu
    }
}

enum Settings {
    static var server: URL? {
        get { UserDefaults.standard.string(forKey: "serverURL").flatMap(normalize) }
        set { UserDefaults.standard.set(newValue?.absoluteString, forKey: "serverURL") }
    }

    /// Accepts "example.com/musca" and adds the scheme and closing slash.
    static func normalize(_ text: String) -> URL? {
        var text = text.trimmingCharacters(in: .whitespacesAndNewlines)
        if text.isEmpty { return nil }
        if !text.contains("://") { text = "https://" + text }
        if !text.hasSuffix("/") && !text.hasSuffix(".php") { text += "/" }
        guard let url = URL(string: text), ["http", "https"].contains(url.scheme), url.host()?.isEmpty == false else { return nil }
        return url
    }
}
