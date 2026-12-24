// Runs in the embedded YouTube player. WebKit always publishes a Now Playing entry for the frame that makes
// the sound, so that is Musca's only entry (a second one from the app would show up twice in the menu bar).
// The frame's real media session carries Musca's song and sends its buttons to Musca; YouTube gets a
// stand-in that does nothing. Spotify's player keeps its own session; only previous and next go to Musca.
(() => {
  const spotify = location.hostname === 'open.spotify.com';
  if (window.top === window || !(spotify || /(^|\.)youtube(-nocookie)?\.com$/.test(location.hostname)) || !navigator.mediaSession) return;
  const real = navigator.mediaSession;
  const actions = spotify ? ['previoustrack', 'nexttrack'] : ['play', 'pause', 'previoustrack', 'nexttrack', 'seekto'];
  // Buttons set before the player exists still work, but macOS shows 10-second skips instead of
  // previous / next. Setting them again when a song starts shows the right ones.
  const bind = () => actions.forEach((action) => {
    try {
      real.setActionHandler(action, null);
      real.setActionHandler(action, (d) => window.top.postMessage({ muscaAction: action, seekTime: d && d.seekTime }, '*'));
    } catch (_) {}
  });
  document.addEventListener('playing', bind, true);
  bind();
  if (spotify) return;
  Object.defineProperty(navigator, 'mediaSession', {
    value: { metadata: null, playbackState: 'none', setActionHandler() {}, setPositionState() {} }, configurable: true,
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
