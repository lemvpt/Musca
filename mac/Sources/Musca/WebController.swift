import AppKit
import WebKit

/// The Musca website, plus everything a browser would normally do around it.
@MainActor
final class WebController: NSObject {
    let view: WKWebView
    let nowPlaying = NowPlaying()
    private(set) var isPlaying = false
    private var home: URL?
    private var pendingSignIn: (state: String, callback: URL)?

    override init() {
        let config = WKWebViewConfiguration()
        config.mediaTypesRequiringUserActionForPlayback = [] // media keys must be able to start sound
        config.preferences.inactiveSchedulingPolicy = .none   // keep running with the window closed
        config.applicationNameForUserAgent = "Version/18.6 Safari/605.1.15 MuscaMac/0.1"
        view = WKWebView(frame: .zero, configuration: config)
        super.init()
        for (name, mainFrameOnly) in [("bridge", true), ("embed", false)] {
            guard let file = Bundle.main.url(forResource: name, withExtension: "js"),
                  let source = try? String(contentsOf: file, encoding: .utf8) else { continue }
            config.userContentController.addUserScript(WKUserScript(source: source, injectionTime: .atDocumentStart, forMainFrameOnly: mainFrameOnly))
        }
        view.configuration.userContentController.add(WeakHandler(self), name: "musca")
        view.navigationDelegate = self
        view.uiDelegate = self
        view.underPageBackgroundColor = NSColor(srgbRed: 0.055, green: 0.055, blue: 0.055, alpha: 1)
        view.allowsMagnification = false
        #if DEBUG
        view.isInspectable = true
        #endif
        nowPlaying.onAction = { [weak self] action, time in self?.perform(action, seekTime: time) }
        nowPlaying.onArtwork = { [weak self] source, jpeg in
            self?.view.callAsyncJavaScript("window.__muscaArtwork && window.__muscaArtwork(source, cropped)",
                                           arguments: ["source": source, "cropped": "data:image/jpeg;base64," + jpeg.base64EncodedString()],
                                           in: nil, in: .page)
        }
    }

    func open(_ url: URL) {
        home = url
        view.load(URLRequest(url: url))
    }

    func perform(_ action: String, seekTime: Double? = nil) {
        let details: [String: Any] = seekTime.map { ["seekTime": $0] } ?? [:]
        view.callAsyncJavaScript("window.__muscaMediaAction && window.__muscaMediaAction(action, details)",
                                 arguments: ["action": action, "details": details], in: nil, in: .page)
    }

    /// Google refuses to sign in inside app windows. `url` is Google's page as the Musca server built it:
    /// open it in the normal browser. The server's callback page then opens musca://youtube with the answer.
    private func signInWithGoogle(_ url: URL, callback: URL) {
        guard var google = URLComponents(url: url, resolvingAgainstBaseURL: false),
              let index = google.queryItems?.firstIndex(where: { $0.name == "state" }),
              let state = google.queryItems?[index].value, !state.isEmpty else { return }
        google.queryItems?[index].value = "app." + state // tells the callback page to return to the app
        guard let address = google.url else { return }
        pendingSignIn = (state, callback)
        openExternally(address)
    }

    /// Any web page can open a musca:// address, so only the answer to our own sign-in counts, and only once.
    func finishSignIn(_ url: URL) {
        guard url.scheme == "musca", url.host() == "youtube", let pending = pendingSignIn,
              let answer = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems,
              answer.first(where: { $0.name == "state" })?.value == pending.state,
              var finish = URLComponents(url: pending.callback, resolvingAgainstBaseURL: false) else { return }
        pendingSignIn = nil
        finish.queryItems = (finish.queryItems ?? []) + answer.filter { ["state", "code", "error"].contains($0.name) && $0.value?.isEmpty == false }
        // A code can contain "+", which PHP would read as a space.
        finish.percentEncodedQuery = finish.percentEncodedQuery?.replacingOccurrences(of: "+", with: "%2B")
        if let url = finish.url { view.load(URLRequest(url: url)) }
    }

    /// The Musca callback address, if this is a sign-in page that will return there.
    private func signInCallback(_ url: URL) -> URL? {
        guard let text = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems?.first(where: { $0.name == "redirect_uri" })?.value,
              let callback = URL(string: text), isHome(callback), callback.path().hasSuffix("/api/youtube.php") else { return nil }
        return callback
    }

    private func isHome(_ url: URL?) -> Bool {
        guard let url, let home else { return false }
        return url.scheme == home.scheme && url.host() == home.host() && url.port == home.port
    }
}

/// WKUserContentController keeps its handler alive; this avoids a retain cycle.
private final class WeakHandler: NSObject, WKScriptMessageHandler {
    weak var target: WebController?
    init(_ target: WebController) { self.target = target }
    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        target?.receive(message)
    }
}

extension WebController: WKNavigationDelegate, WKUIDelegate, WKDownloadDelegate {
    func receive(_ message: WKScriptMessage) {
        // Only the Musca page itself may control the media keys, never an embedded frame.
        guard message.frameInfo.isMainFrame, isHome(message.frameInfo.request.url), let body = message.body as? [String: Any] else { return }
        if body["type"] as? String == "state" { isPlaying = body["state"] as? String == "playing" }
        nowPlaying.handle(body)
    }

    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction, decisionHandler: @escaping @MainActor (WKNavigationActionPolicy) -> Void) {
        if action.shouldPerformDownload { return decisionHandler(.download) }
        // Embedded players load freely; anything that would leave Musca opens in the browser.
        if action.targetFrame?.isMainFrame == true, let url = action.request.url, !isHome(url), url.scheme != "about" {
            if let callback = signInCallback(url) { signInWithGoogle(url, callback: callback) } else { openExternally(url) }
            return decisionHandler(.cancel)
        }
        decisionHandler(.allow)
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse, decisionHandler: @escaping @MainActor (WKNavigationResponsePolicy) -> Void) {
        let disposition = (response.response as? HTTPURLResponse)?.value(forHTTPHeaderField: "Content-Disposition") ?? ""
        decisionHandler(disposition.lowercased().hasPrefix("attachment") || !response.canShowMIMEType ? .download : .allow)
    }

    func webView(_ webView: WKWebView, didCommit navigation: WKNavigation!) {
        isPlaying = false
        nowPlaying.clear()
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        isPlaying = false
        nowPlaying.clear()
        webView.reload()
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        let code = (error as NSError).code
        if code == NSURLErrorCancelled || code == 102 { return } // replaced by another load, or became a download
        let alert = NSAlert()
        alert.messageText = "Musca couldn't be opened"
        alert.informativeText = error.localizedDescription
        alert.addButton(withTitle: "Try Again")
        alert.addButton(withTitle: "Cancel")
        if alert.runModal() == .alertFirstButtonReturn, let home { open(home) }
    }

    // target="_blank" links
    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration, for action: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        if let url = action.request.url { openExternally(url) }
        return nil
    }

    private func openExternally(_ url: URL) {
        if ["http", "https"].contains(url.scheme) { NSWorkspace.shared.open(url) }
    }

    func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping @MainActor () -> Void) {
        let alert = NSAlert()
        alert.messageText = message
        alert.runModal()
        completionHandler()
    }

    func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping @MainActor (Bool) -> Void) {
        let alert = NSAlert()
        alert.messageText = message
        alert.addButton(withTitle: "OK")
        alert.addButton(withTitle: "Cancel")
        completionHandler(alert.runModal() == .alertFirstButtonReturn)
    }

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) { download.delegate = self }
    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) { download.delegate = self }

    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse, suggestedFilename: String, completionHandler: @escaping @MainActor (URL?) -> Void) {
        let folder = FileManager.default.urls(for: .downloadsDirectory, in: .userDomainMask)[0]
        let name = suggestedFilename as NSString
        var file = folder.appendingPathComponent(suggestedFilename)
        var n = 2
        while FileManager.default.fileExists(atPath: file.path) {
            file = folder.appendingPathComponent("\(name.deletingPathExtension) \(n).\(name.pathExtension)")
            n += 1
        }
        completionHandler(file)
    }
}
