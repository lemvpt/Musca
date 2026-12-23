#if DEBUG
import AppKit
import WebKit

/// Test builds only: runs lines from standard input. "js <code>" runs in the page, "close" / "show" move the window.
@MainActor
enum DebugConsole {
    static func start(web: WebController, window: NSWindow) {
        guard CommandLine.arguments.contains("-debugConsole") else { return }
        Thread.detachNewThread {
            while let line = readLine() {
                Task { @MainActor in
                    if line == "close" { window.performClose(nil); print("visible: \(window.isVisible)") }
                    else if line == "show" { window.makeKeyAndOrderFront(nil); print("visible: \(window.isVisible)") }
                    else if line.hasPrefix("js ") {
                        do {
                            let value = try await web.view.callAsyncJavaScript(String(line.dropFirst(3)), arguments: [:], in: nil, contentWorld: .page)
                            print("=> \(value ?? "nil")")
                        } catch { print("error: \(error)") }
                    }
                    fflush(stdout)
                }
            }
        }
    }
}
#endif
