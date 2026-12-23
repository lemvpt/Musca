// Runs in the embedded YouTube player. WebKit always publishes its own Now Playing entry for the frame
// that makes the sound, and macOS may show that one instead of the app's. So the frame's real media
// session carries Musca's song and sends its buttons to Musca; YouTube gets a stand-in that does nothing.
(() => {
  if (window.top === window || !/(^|\.)youtube(-nocookie)?\.com$/.test(location.hostname) || !navigator.mediaSession) return;
  const real = navigator.mediaSession;
  Object.defineProperty(navigator, 'mediaSession', {
    value: { metadata: null, playbackState: 'none', setActionHandler() {}, setPositionState() {} }, configurable: true,
  });
  ['play', 'pause', 'previoustrack', 'nexttrack', 'seekto'].forEach((action) => {
    try {
      real.setActionHandler(action, (d) => window.top.postMessage({ muscaAction: action, seekTime: d && d.seekTime }, '*'));
    } catch (_) {}
  });
  window.addEventListener('message', (e) => {
    const m = e.source === window.top && e.data && e.data.muscaMedia;
    if (!m) return;
    e.stopImmediatePropagation();
    try {
      if (m.type === 'metadata') {
        real.metadata = new MediaMetadata({
          title: m.title, artist: m.artist, album: m.album, artwork: m.artwork ? [{ src: m.artwork }] : [],
        });
      } else if (m.type === 'state') {
        real.playbackState = m.state;
      } else if (m.type === 'position' && m.duration > 0) {
        real.setPositionState({ duration: m.duration, position: Math.min(m.position, m.duration), playbackRate: 1 });
      }
    } catch (_) {}
  }, true);
  window.top.postMessage({ muscaAction: 'hello' }, '*');
})();
