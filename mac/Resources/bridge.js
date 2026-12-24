// Runs in the Musca page before its own scripts. The website already describes playback through the
// standard navigator.mediaSession; this replaces that object so the app receives it instead of WebKit.
(() => {
  const YOUTUBE = /^https:\/\/www\.youtube(-nocookie)?\.com$/;
  const handlers = {};
  const last = {}; // newest message of each type, for a player frame that loads later

  // The YouTube frame shows the song in Musca's Now Playing entry (see embed.js).
  const toFrames = (msg) => document.querySelectorAll('iframe').forEach((f) => {
    let origin = '';
    try { origin = new URL(f.src).origin; } catch (_) {}
    if (YOUTUBE.test(origin)) f.contentWindow.postMessage({ muscaMedia: msg }, origin);
  });
  const post = (msg) => {
    last[msg.type] = msg;
    try { window.webkit.messageHandlers.musca.postMessage(msg); } catch (_) {}
    toFrames(msg);
  };
  let metadata = null;
  let playbackState = 'none';
  const session = {
    get metadata() { return metadata; },
    set metadata(m) {
      metadata = m;
      post({
        type: 'metadata',
        title: (m && m.title) || '', artist: (m && m.artist) || '', album: (m && m.album) || '',
        artwork: (m && m.artwork && m.artwork[0] && m.artwork[0].src) || '',
      });
    },
    get playbackState() { return playbackState; },
    set playbackState(s) { playbackState = s; post({ type: 'state', state: String(s) }); },
    setActionHandler(action, fn) { if (fn) handlers[action] = fn; else delete handlers[action]; },
    setPositionState(p) {
      if (p) post({ type: 'position', position: Number(p.position) || 0, duration: Number(p.duration) || 0 });
    },
  };
  Object.defineProperty(navigator, 'mediaSession', { value: session, configurable: true });

  // Called by the app's Playback menu, and for the buttons of the Now Playing entry.
  const run = (action, details) => { if (handlers[action]) handlers[action](Object.assign({ action }, details || {})); };
  Object.defineProperty(window, '__muscaMediaAction', { value: run });

  // The app crops the cover to a square; pass it on if that song is still the current one.
  Object.defineProperty(window, '__muscaArtwork', {
    value: (source, cropped) => {
      if (last.metadata && last.metadata.artwork === source) toFrames(Object.assign({}, last.metadata, { artwork: cropped }));
    },
  });

  // The buttons of the Now Playing entry (see embed.js).
  window.addEventListener('message', (e) => {
    if (!(YOUTUBE.test(e.origin) || e.origin === 'https://open.spotify.com') || !e.data || typeof e.data.muscaAction !== 'string') return;
    e.stopImmediatePropagation();
    if (e.data.muscaAction === 'hello') Object.values(last).forEach(toFrames);
    else run(e.data.muscaAction, { seekTime: e.data.seekTime });
  }, true);

  // The website loops a silent sound so browsers show Musca's session, not YouTube's. Not needed here.
  const NativeAudio = window.Audio;
  window.Audio = function Audio(src) {
    if (String(src || '').startsWith('blob:')) return { play: () => Promise.resolve(), pause() {}, loop: true, preload: '' };
    return new NativeAudio(src);
  };
})();
