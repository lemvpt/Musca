(() => {
  const state = {
    queue: [],
    index: -1,
    isPlaying: false,
    activeEngine: null, // 'yt' | 'sp_embed'
    ytPlayer: null,
    ytReady: false,
    ytApiLoading: false,
    pendingYtVideoId: null,
    volume: 85,
    muted: false,
    onPrev: null,
    timer: null,
    onTrackChange: null,
    onResolveNeeded: null,
    onUnplayable: null,
    onSourceSwitched: null,
    onPlayState: null,
    playToken: 0,
    scrubbing: false,
  };

  const els = {};

  function formatTime(sec) {
    const s = Math.max(0, Math.floor(sec || 0));
    const m = Math.floor(s / 60);
    const r = s % 60;
    return `${m}:${r < 10 ? '0' : ''}${r}`;
  }

  function initDom() {
    els.bar = document.getElementById('player-bar');
    els.title = document.getElementById('p-title');
    els.artist = document.getElementById('p-artist');
    els.source = document.getElementById('p-source');
    els.toggle = document.getElementById('p-toggle');
    els.prev = document.getElementById('p-prev');
    els.next = document.getElementById('p-next');
    els.time = document.getElementById('p-time');
    els.volume = document.getElementById('p-volume');
    els.mute = document.getElementById('p-mute');
    els.ban = document.getElementById('p-ban');
    els.seekBar = document.getElementById('player-seek-bar');
    els.progressFill = document.getElementById('player-progress-fill');
    els.iconPlay = document.getElementById('p-icon-play');
    els.iconPause = document.getElementById('p-icon-pause');
    els.artWrap = document.getElementById('player-art-wrap');
    els.artImg = document.getElementById('player-art-img');
    els.artPlaceholder = document.getElementById('player-art-placeholder');
    els.artZoom = document.getElementById('player-art-zoom');
    els.artZoomImg = document.getElementById('player-art-zoom-img');
    els.drawer = document.getElementById('embed-drawer');
    els.embedTitle = document.getElementById('embed-title');
    els.embedClose = document.getElementById('embed-close');
    els.ytHost = document.getElementById('yt-player-host');
    els.spHost = document.getElementById('sp-embed-host');
    els.np = {
      sheet: document.getElementById('np-sheet'),
      close: document.getElementById('np-close'),
      art: document.getElementById('np-art'),
      artEmpty: document.getElementById('np-art-empty'),
      title: document.getElementById('np-title'),
      artist: document.getElementById('np-artist'),
      seek: document.getElementById('np-seek'),
      fill: document.getElementById('np-seek-fill'),
      cur: document.getElementById('np-cur'),
      dur: document.getElementById('np-dur'),
      toggle: document.getElementById('np-toggle'),
      prev: document.getElementById('np-prev'),
      next: document.getElementById('np-next'),
      iconPlay: document.getElementById('np-icon-play'),
      iconPause: document.getElementById('np-icon-pause'),
      ban: document.getElementById('np-ban'),
    };
    initNowPlayingSheet();

    els.toggle.addEventListener('click', togglePlay);
    els.prev.addEventListener('click', prev);
    els.next.addEventListener('click', next);
    els.volume.addEventListener('input', (e) => setVolume(Number(e.target.value)));
    // Let go of the slider after dragging it, so the arrow keys go back to being shortcuts.
    els.volume.addEventListener('pointerup', () => els.volume.blur());
    els.mute.addEventListener('click', toggleMute);
    setVolume(Number(els.volume.value)); // browsers may restore an earlier position on reload
    bindScrubber(els.seekBar);
    els.embedClose.addEventListener('click', () => {
      els.drawer.classList.add('hidden');
    });

    startProgressLoop();
    initMediaSession();
  }

  // ---------- Media Session: title, artist and artwork for the browser / OS media controls ----------
  const hasMediaSession = 'mediaSession' in navigator;
  let keepAlive = null;

  /**
   * The music plays inside YouTube's iframe, so on its own the browser would show YouTube's
   * session. A silent looping <audio> in this page makes this page the active media session,
   * so the OS shows Musca's track info and its play / pause / previous / next buttons work.
   * Desktop only: phones keep their own audio handling.
   */
  function silentLoopUrl() {
    const rate = 8000;
    const n = rate; // one second of silence
    const buf = new ArrayBuffer(44 + n);
    const v = new DataView(buf);
    const str = (o, s) => { for (let i = 0; i < s.length; i++) v.setUint8(o + i, s.charCodeAt(i)); };
    str(0, 'RIFF'); v.setUint32(4, 36 + n, true); str(8, 'WAVE'); str(12, 'fmt ');
    v.setUint32(16, 16, true); v.setUint16(20, 1, true); v.setUint16(22, 1, true);
    v.setUint32(24, rate, true); v.setUint32(28, rate, true); v.setUint16(32, 1, true); v.setUint16(34, 8, true);
    str(36, 'data'); v.setUint32(40, n, true);
    for (let i = 0; i < n; i++) v.setUint8(44 + i, 128);
    return URL.createObjectURL(new Blob([buf], { type: 'audio/wav' }));
  }

  function initMediaSession() {
    if (!hasMediaSession) return;
    const ms = navigator.mediaSession;
    const handlers = {
      play: () => { if (!state.isPlaying) togglePlay(); },
      pause: () => { if (state.isPlaying) togglePlay(); },
      previoustrack: () => prev(),
      nexttrack: () => next(),
      seekto: (d) => {
        const dur = currentDuration();
        if (dur > 0 && d && typeof d.seekTime === 'number') seek(Math.min(1, Math.max(0, d.seekTime / dur)));
      },
      seekbackward: (d) => seekBy(-((d && d.seekOffset) || 10)),
      seekforward: (d) => seekBy((d && d.seekOffset) || 10),
      stop: () => { if (state.isPlaying) togglePlay(); },
    };
    Object.entries(handlers).forEach(([action, fn]) => {
      try { ms.setActionHandler(action, fn); } catch (_) { /* action not supported here */ }
    });
    if (!mobileQuery.matches && !window.matchMedia('(pointer: coarse)').matches) {
      keepAlive = new Audio(silentLoopUrl());
      keepAlive.loop = true;
      keepAlive.preload = 'auto';
    }
  }

  function seekBy(sec) {
    if (state.activeEngine !== 'yt' || !state.ytPlayer || typeof state.ytPlayer.getCurrentTime !== 'function') return;
    const dur = state.ytPlayer.getDuration() || 0;
    const to = Math.min(Math.max(0, (state.ytPlayer.getCurrentTime() || 0) + sec), dur || Infinity);
    state.ytPlayer.seekTo(to, true);
  }

  function updateMediaSession(track) {
    if (!hasMediaSession || !track) return;
    let art = track.artwork_url || '';
    if (!art && (track.source_type === 'ytmusic' || track.source_type === 'youtube') && track.source_id) {
      art = `https://i.ytimg.com/vi/${encodeURIComponent(track.source_id)}/hqdefault.jpg`;
    }
    try {
      navigator.mediaSession.metadata = new MediaMetadata({
        title: track.title || 'Unknown Track',
        artist: track.artist_name || '',
        album: track.album_name || 'Musca',
        artwork: art ? [{ src: art, sizes: '480x360', type: 'image/jpeg' }] : [],
      });
    } catch (_) {}
  }

  function mediaSessionPlaying(playing) {
    if (keepAlive) {
      if (playing) keepAlive.play().catch(() => {});
      else keepAlive.pause();
    }
    if (hasMediaSession) navigator.mediaSession.playbackState = playing ? 'playing' : 'paused';
  }

  function mediaSessionPosition(cur, dur) {
    if (!hasMediaSession || !navigator.mediaSession.setPositionState || !(dur > 0)) return;
    try {
      navigator.mediaSession.setPositionState({ duration: dur, position: Math.min(Math.max(0, cur), dur), playbackRate: 1 });
    } catch (_) {}
  }

  // ---------- Mobile "Now Playing" sheet ----------
  const mobileQuery = window.matchMedia('(max-width: 760px)');

  function openSheet() {
    const np = els.np;
    if (!np.sheet || !mobileQuery.matches) return;
    np.sheet.classList.remove('hidden');
    np.sheet.classList.add('is-closed');
    np.sheet.setAttribute('aria-hidden', 'false');
    document.body.classList.add('np-open');
    void np.sheet.offsetHeight; // force layout so the slide-up transition runs
    np.sheet.classList.remove('is-closed');
  }

  function closeSheet() {
    const np = els.np;
    if (!np.sheet || np.sheet.classList.contains('hidden')) return;
    np.sheet.style.transform = '';
    np.sheet.classList.add('is-closed');
    np.sheet.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('np-open');
    setTimeout(() => {
      if (np.sheet.classList.contains('is-closed')) np.sheet.classList.add('hidden');
    }, 300);
  }

  function initNowPlayingSheet() {
    const np = els.np;
    if (!np.sheet) return;

    // Tap on the player bar opens the sheet, except on its buttons / seek bar.
    els.bar.addEventListener('click', (e) => {
      if (e.target.closest('button, input, a, #player-seek-bar')) return;
      openSheet();
    });

    np.close.addEventListener('click', closeSheet);
    np.toggle.addEventListener('click', togglePlay);
    np.prev.addEventListener('click', prev);
    np.next.addEventListener('click', next);
    bindScrubber(np.seek);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') closeSheet();
    });
    mobileQuery.addEventListener('change', (e) => { if (!e.matches) closeSheet(); });

    // Swipe down to close: the sheet follows the finger, closes past 120px or on a quick flick.
    let startY = 0;
    let startT = 0;
    let dy = 0;
    let dragging = false;
    np.sheet.addEventListener('touchstart', (e) => {
      if (e.touches.length !== 1 || e.target.closest('#np-seek')) return;
      dragging = true;
      startY = e.touches[0].clientY;
      startT = Date.now();
      dy = 0;
      np.sheet.classList.add('is-dragging');
    }, { passive: true });
    np.sheet.addEventListener('touchmove', (e) => {
      if (!dragging) return;
      dy = Math.max(0, e.touches[0].clientY - startY);
      np.sheet.style.transform = `translateY(${dy}px)`;
    }, { passive: true });
    const endDrag = () => {
      if (!dragging) return;
      dragging = false;
      np.sheet.classList.remove('is-dragging');
      const velocity = dy / Math.max(1, Date.now() - startT);
      if (dy > 120 || (dy > 30 && velocity > 0.6)) {
        closeSheet();
      } else {
        np.sheet.style.transform = '';
      }
    };
    np.sheet.addEventListener('touchend', endDrag);
    np.sheet.addEventListener('touchcancel', endDrag);
  }

  function updateSheetMeta(track) {
    const np = els.np;
    if (!np || !np.sheet) return;
    np.title.textContent = track ? (track.title || 'Unknown Track') : els.title.textContent;
    np.artist.textContent = track ? (track.artist_name || '') : '';
  }

  function currentDuration() {
    if (state.activeEngine === 'yt' && state.ytPlayer && typeof state.ytPlayer.getDuration === 'function') {
      const d = state.ytPlayer.getDuration() || 0;
      if (d > 0) return d;
    }
    const t = state.queue[state.index];
    return t ? Number(t.duration_sec) || 0 : 0;
  }

  /**
   * Seek bar: press to jump, or drag to scrub. While dragging the bar and time follow the
   * pointer; the track jumps when the pointer is released.
   */
  function bindScrubber(bar) {
    if (!bar) return;
    let ratio = 0;
    let pointerId = null;
    const ratioAt = (e) => {
      const rect = bar.getBoundingClientRect();
      return rect.width > 0 ? Math.min(1, Math.max(0, (e.clientX - rect.left) / rect.width)) : 0;
    };
    const preview = () => {
      const dur = currentDuration();
      paintProgress(ratio * dur, dur);
    };
    const end = (commit) => {
      if (pointerId === null) return;
      try { bar.releasePointerCapture(pointerId); } catch (_) {}
      pointerId = null;
      state.scrubbing = false;
      document.body.classList.remove('is-scrubbing');
      if (commit) seek(ratio);
    };
    bar.addEventListener('pointerdown', (e) => {
      if (e.button > 0 || state.index < 0) return;
      e.preventDefault();
      e.stopPropagation();
      pointerId = e.pointerId;
      try { bar.setPointerCapture(pointerId); } catch (_) {}
      state.scrubbing = true;
      document.body.classList.add('is-scrubbing');
      ratio = ratioAt(e);
      preview();
    });
    bar.addEventListener('pointermove', (e) => {
      if (e.pointerId !== pointerId) return;
      ratio = ratioAt(e);
      preview();
    });
    bar.addEventListener('pointerup', (e) => { if (e.pointerId === pointerId) end(true); });
    bar.addEventListener('pointercancel', (e) => { if (e.pointerId === pointerId) end(false); });
    bar.addEventListener('lostpointercapture', () => end(true));
    // The bar sits inside the player bar, whose click opens the Now Playing sheet on phones.
    bar.addEventListener('click', (e) => e.stopPropagation());
  }

  function startProgressLoop() {
    if (state.timer) clearInterval(state.timer);
    state.timer = setInterval(() => {
      if (state.activeEngine === 'yt' && state.ytPlayer && typeof state.ytPlayer.getCurrentTime === 'function') {
        const cur = state.ytPlayer.getCurrentTime() || 0;
        const dur = state.ytPlayer.getDuration() || 0;
        updateProgressUi(cur, dur);
        if (state.isPlaying) mediaSessionPosition(cur, dur);
      }
    }, 500);
  }

  function updateProgressUi(curSec, durSec) {
    if (state.scrubbing) return; // the pointer drives the bar while dragging
    paintProgress(curSec, durSec);
  }

  function paintProgress(curSec, durSec) {
    els.time.textContent = `${formatTime(curSec)} / ${formatTime(durSec)}`;
    const pct = durSec > 0 ? Math.min(100, (curSec / durSec) * 100) : 0;
    els.progressFill.style.width = `${pct}%`;
    if (els.np && els.np.sheet) {
      els.np.fill.style.width = `${pct}%`;
      els.np.cur.textContent = formatTime(curSec);
      els.np.dur.textContent = formatTime(durSec);
    }
  }

  function setPlayButtonLabel(playing) {
    state.isPlaying = playing;
    mediaSessionPlaying(playing);
    if (typeof state.onPlayState === 'function') state.onPlayState(playing);
    els.iconPlay.classList.toggle('hidden', playing);
    els.iconPause.classList.toggle('hidden', !playing);
    els.toggle.setAttribute('aria-label', playing ? 'Pause' : 'Play');
    els.toggle.setAttribute('title', playing ? 'Pause' : 'Play');
    if (els.np && els.np.sheet) {
      els.np.iconPlay.classList.toggle('hidden', playing);
      els.np.iconPause.classList.toggle('hidden', !playing);
      els.np.toggle.setAttribute('aria-label', playing ? 'Pause' : 'Play');
    }
  }

  function updateArtwork(track) {
    let url = track.artwork_url || '';
    if (!url && (track.source_type === 'ytmusic' || track.source_type === 'youtube') && track.source_id) {
      url = `https://i.ytimg.com/vi/${encodeURIComponent(track.source_id)}/hqdefault.jpg`;
    }
    // YouTube hq/sd thumbnails are 4:3 with the 16:9 frame letterboxed: zoom past the black bars.
    const letterboxed = /ytimg\.com\/vi\/[^/]+\/(hq|sd)default/.test(url);
    els.artZoomImg.classList.toggle('is-letterboxed', letterboxed);
    if (url) {
      // Small thumbnail: YouTube's 16:9 mq image has no bars and is plenty for 52px.
      els.artImg.src = letterboxed ? url.replace(/\/(hq|sd)default/, '/mqdefault') : url;
      els.artZoomImg.src = url;
      els.artImg.classList.remove('hidden');
      els.artPlaceholder.classList.add('hidden');
      els.artZoom.classList.remove('hidden');
      if (els.np && els.np.art) {
        els.np.art.classList.toggle('is-letterboxed', letterboxed);
        els.np.art.src = url;
        els.np.art.classList.remove('hidden');
        els.np.artEmpty.classList.add('hidden');
      }
    } else {
      els.artImg.removeAttribute('src');
      els.artZoomImg.removeAttribute('src');
      els.artImg.classList.add('hidden');
      els.artPlaceholder.classList.remove('hidden');
      els.artZoom.classList.add('hidden');
      if (els.np && els.np.art) {
        els.np.art.removeAttribute('src');
        els.np.art.classList.add('hidden');
        els.np.artEmpty.classList.remove('hidden');
      }
    }
  }

  function altSources(track) {
    if (Array.isArray(track.alt_sources)) return track.alt_sources;
    try {
      const list = JSON.parse(track.alt_sources || '[]');
      return Array.isArray(list) ? list.filter((a) => a && a.id) : [];
    } catch (_) {
      return [];
    }
  }

  // One shared loader for the IFrame API (used by the main player and the playback probe).
  let ytApiPromise = null;
  function loadYouTubeApi() {
    if (window.YT && window.YT.Player) return Promise.resolve(window.YT);
    if (ytApiPromise) return ytApiPromise;
    ytApiPromise = new Promise((resolve) => {
      const prev = window.onYouTubeIframeAPIReady;
      window.onYouTubeIframeAPIReady = () => {
        if (typeof prev === 'function') prev();
        resolve(window.YT);
      };
      const tag = document.createElement('script');
      tag.src = 'https://www.youtube.com/iframe_api';
      document.head.appendChild(tag);
    });
    return ytApiPromise;
  }

  function ensureYouTubeApi(videoId) {
    if (state.ytReady && state.ytPlayer) {
      if (videoId) {
        state.ytPlayer.loadVideoById(videoId);
        applyVolume();
      }
      return;
    }

    if (videoId) state.pendingYtVideoId = videoId;
    if (state.ytApiLoading) return;
    state.ytApiLoading = true;

    const mountDiv = document.createElement('div');
    mountDiv.id = 'yt-iframe-target';
    els.ytHost.innerHTML = '';
    els.ytHost.appendChild(mountDiv);

    loadYouTubeApi().then(() => {
      state.ytPlayer = new window.YT.Player('yt-iframe-target', {
        height: '190',
        width: '340',
        videoId: state.pendingYtVideoId || '',
        playerVars: {
          autoplay: 1,
          controls: 1,
          rel: 0,
          modestbranding: 1,
          playsinline: 1,
        },
        events: {
          onReady: (ev) => {
            state.ytReady = true;
            applyVolume();
            if (state.pendingYtVideoId) {
              ev.target.loadVideoById(state.pendingYtVideoId);
              state.pendingYtVideoId = null;
            }
          },
          onStateChange: (ev) => {
            if (ev.data === window.YT.PlayerState.PLAYING) {
              setPlayButtonLabel(true);
            } else if (ev.data === window.YT.PlayerState.PAUSED) {
              setPlayButtonLabel(false);
            } else if (ev.data === window.YT.PlayerState.ENDED) {
              setPlayButtonLabel(false);
              state.auto = true; // moving on by itself, not because of a key or a click
              next();
              state.auto = false;
            }
          },
          onError: (ev) => {
            const current = state.queue[state.index];
            if (!current) return;
            // 153: YouTube refuses this page, not this song. Stop; every other song would fail the same way.
            if (Number(ev && ev.data) === 153) {
              setPlayButtonLabel(false);
              if (typeof state.onRefused === 'function') state.onRefused();
              return;
            }
            const alts = altSources(current);
            current._altIdx = current._altIdx || 0;
            if (current._altIdx < alts.length) {
              const alt = alts[current._altIdx++];
              current.source_id = alt.id;
              current.source_type = alt.t === 'ytmusic' ? 'ytmusic' : 'youtube';
              if (typeof state.onSourceSwitched === 'function') state.onSourceSwitched(current, alt);
              state.ytPlayer.loadVideoById(alt.id);
              return;
            }
            if (current.spotify_uri && !current._spotifyTried) {
              current._spotifyTried = true;
              const id = current.spotify_uri.replace('spotify:track:', '');
              playSpotifyEmbed(id, current);
            } else {
              skipUnplayable(state.index, `YouTube error ${ev && ev.data !== undefined ? ev.data : ''}`.trim());
            }
          },
        },
      });
    });
  }

  /**
   * Playback probe: really tries to play each YouTube track in hidden, muted players and reports
   * which ones the embedded player refuses (e.g. error 150 "embedding disabled by the label"),
   * which no server-side check can detect.
   * Each track's alternates (other videos from the same search) are tried before giving up.
   * Resolves to [{ track, ok, reason, switchedTo }]. Spotify tracks are not probed (checked server-side).
   */
  async function probeTracks(tracks, onProgress, concurrency = 3, onResult = null) {
    const results = new Array(tracks.length);
    const todo = [];
    tracks.forEach((t, i) => {
      if ((t.source_type === 'ytmusic' || t.source_type === 'youtube') && t.source_id) {
        todo.push(i);
      } else if (t.source_type === 'spotify' && t.source_id) {
        results[i] = { track: t, ok: true, reason: 'spotify' };
      } else {
        results[i] = { track: t, ok: false, reason: 'No playable source' };
      }
    });
    let done = tracks.length - todo.length;
    if (typeof onProgress === 'function') onProgress(done, tracks.length);
    if (!todo.length) return results;

    const YT = await loadYouTubeApi();
    let refused = false;
    let host = document.getElementById('yt-probe-host');
    if (!host) {
      host = document.createElement('div');
      host.id = 'yt-probe-host';
      host.setAttribute('aria-hidden', 'true');
      host.style.cssText = 'position:fixed;left:-10000px;top:0;width:320px;height:180px;overflow:hidden;opacity:0;pointer-events:none;';
      document.body.appendChild(host);
    }

    const makeWorker = () => new Promise((resolve) => {
      const mount = document.createElement('div');
      host.appendChild(mount);
      const w = { player: null, pending: null };
      const finish = (ok, reason) => {
        if (!w.pending) return;
        const p = w.pending;
        w.pending = null;
        clearTimeout(p.timer);
        try { w.player.stopVideo(); } catch (_) {}
        p.resolve({ ok, reason });
      };
      w.player = new YT.Player(mount, {
        width: '320',
        height: '180',
        playerVars: { autoplay: 1, mute: 1, controls: 0, playsinline: 1, rel: 0 },
        events: {
          onReady: () => resolve(w),
          onStateChange: (ev) => {
            if (ev.data === YT.PlayerState.PLAYING) finish(true, 'played');
          },
          onError: (ev) => {
            // 153: YouTube refuses this page, whatever the song, so it says nothing about the track.
            if (Number(ev.data) === 153) { refused = true; finish(true, 'timeout'); } else finish(false, `YouTube error ${ev.data}`);
          },
        },
      });
      w.probe = (videoId) => new Promise((res) => {
        w.pending = {
          resolve: res,
          // No answer in time (slow network, autoplay policy): inconclusive, keep the track.
          timer: setTimeout(() => finish(true, 'timeout'), 15000),
        };
        try {
          w.player.mute();
          w.player.loadVideoById(videoId);
        } catch (e) {
          finish(true, 'probe error');
        }
      });
      w.destroy = () => { try { w.player.destroy(); } catch (_) {} mount.remove(); };
    });

    const workers = await Promise.all(
      Array.from({ length: Math.min(concurrency, todo.length) }, makeWorker)
    );
    let cursor = 0;
    await Promise.all(workers.map(async (w) => {
      while (cursor < todo.length) {
        const i = todo[cursor++];
        const t = tracks[i];
        const candidates = [{ t: t.source_type, id: t.source_id }, ...altSources(t)];
        let r = { ok: false, reason: 'No playable source' };
        let switchedTo = null;
        let firstUnsure = -1;
        for (let c = 0; c < candidates.length; c++) {
          r = await w.probe(candidates[c].id);
          if (r.ok && r.reason !== 'timeout') {
            if (c > 0) switchedTo = candidates[c];
            break;
          }
          // No answer in time: try one more video before settling for "unsure".
          if (r.ok) {
            if (firstUnsure < 0) firstUnsure = c;
            else break;
          }
        }
        if (!(r.ok && r.reason !== 'timeout') && firstUnsure >= 0) {
          r = { ok: true, reason: 'timeout' };
          switchedTo = firstUnsure > 0 ? candidates[firstUnsure] : null;
        }
        results[i] = { track: t, ok: r.ok, reason: r.reason, switchedTo, refused };
        if (typeof onResult === 'function') {
          try { onResult(results[i]); } catch (_) {}
        }
        done++;
        if (typeof onProgress === 'function') onProgress(done, tracks.length);
      }
    }));
    workers.forEach((w) => w.destroy());
    return results;
  }

  function playSpotifyEmbed(trackId, track) {
    stopActiveEngines('sp');
    els.ytHost.classList.add('hidden');
    els.spHost.classList.remove('hidden');

    state.activeEngine = 'sp_embed';
    els.spHost.innerHTML = `<iframe src="https://open.spotify.com/embed/track/${encodeURIComponent(trackId)}?theme=0" height="152" allow="autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture" loading="lazy"></iframe>`;
    els.embedTitle.textContent = `${track.artist_name} — ${track.title} (Spotify Embed)`;
    els.drawer.classList.remove('hidden');
    setPlayButtonLabel(false);
  }

  function stopActiveEngines(except) {
    if (except !== 'yt' && state.ytPlayer && typeof state.ytPlayer.pauseVideo === 'function') {
      try { state.ytPlayer.pauseVideo(); } catch (_) {}
    }
    if (except !== 'sp') {
      els.spHost.innerHTML = '';
    }
  }

  // Failed to play, or blacklisted by the user: shown disabled and skipped.
  const isUnplayable = (t) => !t || t.play_state === 'unplayable' || t.play_state === 'blocked';

  /**
   * Blacklisted tracks: mark them in the queue; if the current one is among them, stop it and
   * move on to the next playable track.
   */
  function blockTracks(ids) {
    const set = new Set((ids || []).map(Number));
    state.queue.forEach((t) => { if (t && set.has(Number(t.id))) t.play_state = 'blocked'; });
    const cur = state.queue[state.index];
    if (!cur || !set.has(Number(cur.id))) return;
    const nextIdx = playableFrom(state.index + 1, 1);
    if (nextIdx >= 0) {
      playAt(nextIdx);
      return;
    }
    stopActiveEngines('none');
    state.activeEngine = null;
    state.index = -1;
    setPlayButtonLabel(false);
    showIdle();
    setBanEnabled(false);
  }

  function setBanEnabled(on) {
    if (els.ban) els.ban.disabled = !on;
    if (els.np && els.np.ban) els.np.ban.disabled = !on;
  }

  /** Next playable index from `from` in `dir` (+1 / -1), wrapping around; -1 if none. */
  function playableFrom(from, dir) {
    const n = state.queue.length;
    for (let step = 0; step < n; step++) {
      const i = ((from + dir * step) % n + n) % n;
      if (!isUnplayable(state.queue[i])) return i;
    }
    return -1;
  }

  /**
   * A track that cannot play stays in the list, greyed out, is reported so it is never suggested
   * again, and is skipped from now on; playback moves on to the next playable track.
   */
  function skipUnplayable(index, reason) {
    const track = state.queue[index];
    if (!track) return;
    track.play_state = 'unplayable';
    if (typeof state.onUnplayable === 'function') {
      state.onUnplayable(track, reason);
    }
    const nextIdx = playableFrom(index + 1, 1);
    if (nextIdx < 0) {
      stopActiveEngines('none');
      state.activeEngine = null;
      state.index = -1;
      setPlayButtonLabel(false);
      els.title.textContent = 'No playable tracks left';
      els.artist.textContent = '';
      updateSheetMeta(null);
      els.source.textContent = '';
      return;
    }
    playAt(nextIdx);
  }

  async function playAt(index, dir = 1) {
    if (index < 0 || index >= state.queue.length) return;
    if (isUnplayable(state.queue[index])) {
      index = playableFrom(index, dir);
      if (index < 0) return;
    }
    state.index = index;
    setBanEnabled(true);
    const token = ++state.playToken;
    let track = state.queue[index];

    els.bar.classList.remove('hidden');
    els.title.textContent = track.title || 'Unknown Track';
    els.artist.textContent = track.artist_name || '';
    updateArtwork(track);
    updateSheetMeta(track);
    updateMediaSession(track);
    // Start the page's media session inside the user's click, so the OS controls follow Musca.
    if (keepAlive) keepAlive.play().catch(() => {});

    if ((!track.source_id || track.source_type === 'external') && typeof state.onResolveNeeded === 'function') {
      els.source.textContent = 'RESOLVING...';
      const updated = await state.onResolveNeeded(track);
      if (token !== state.playToken) return; // user picked another track meanwhile
      index = state.index; // the queue may have changed around the song meanwhile
      if (updated && index >= 0) {
        track = updated;
        state.queue[index] = updated;
        updateArtwork(track);
      }
    }

    const srcLabel = (track.source_type || 'external').replace('ytmusic', 'YT MUSIC').toUpperCase();
    els.source.textContent = srcLabel;
    els.embedTitle.textContent = `${track.artist_name} — ${track.title} (${srcLabel})`;
    updateProgressUi(0, track.duration_sec || 0);

    if (typeof state.onTrackChange === 'function') {
      state.onTrackChange(index, track, !!state.auto);
    }

    if ((track.source_type === 'ytmusic' || track.source_type === 'youtube') && track.source_id) {
      stopActiveEngines('yt');
      state.activeEngine = 'yt';
      els.spHost.classList.add('hidden');
      els.ytHost.classList.remove('hidden');
      ensureYouTubeApi(track.source_id);
      return;
    }

    if (track.source_type === 'spotify' && track.source_id) {
      playSpotifyEmbed(track.source_id, track);
      return;
    }

    // No embeddable source could be found: skip it instead of leaving the player stuck.
    skipUnplayable(state.index, 'No playable source'); // onTrackChange may have moved the queue
  }

  function togglePlay() {
    if (state.index < 0 && state.queue.length > 0) {
      playAt(0);
      return;
    }
    if (state.activeEngine === 'yt' && state.ytPlayer && !state.ytReady) return;
    if (state.activeEngine === 'yt' && state.ytPlayer) {
      const ytState = state.ytPlayer.getPlayerState();
      if (ytState === window.YT.PlayerState.PLAYING) {
        state.ytPlayer.pauseVideo();
      } else {
        state.ytPlayer.playVideo();
      }
    } else if (state.activeEngine === 'sp_embed') {
      els.drawer.classList.remove('hidden');
    }
  }

  function next() {
    if (state.queue.length === 0) return;
    playAt((state.index + 1) % state.queue.length, 1);
  }

  function prev() {
    if (state.queue.length === 0) return;
    if (typeof state.onPrev === 'function' && state.onPrev()) return; // the shuffle queue keeps its own history
    if (state.index < 0) { playAt(0); return; } // nothing selected yet: start from the top
    playAt((state.index - 1 + state.queue.length) % state.queue.length, -1);
  }

  function seek(ratio) {
    if (state.activeEngine === 'yt' && state.ytPlayer && typeof state.ytPlayer.getDuration === 'function') {
      const dur = state.ytPlayer.getDuration() || 0;
      if (dur > 0) state.ytPlayer.seekTo(dur * ratio, true);
    }
  }

  function applyVolume() {
    const yt = state.ytPlayer;
    if (!yt || typeof yt.setVolume !== 'function') return;
    yt.setVolume(state.volume);
    if (state.muted) yt.mute();
    else yt.unMute();
  }

  function paintVolume() {
    els.volume.value = String(state.volume);
    els.volume.style.setProperty('--vol', `${state.muted ? 0 : state.volume}%`);
    const label = state.muted ? 'Unmute' : 'Mute';
    els.mute.classList.toggle('is-muted', state.muted);
    els.mute.setAttribute('aria-pressed', state.muted ? 'true' : 'false');
    els.mute.setAttribute('aria-label', label);
    els.mute.title = label;
  }

  /** Choosing a volume also ends a mute. */
  function setVolume(val) {
    state.volume = Math.min(100, Math.max(0, Math.round(val)));
    state.muted = false;
    applyVolume();
    paintVolume();
  }

  function toggleMute() {
    state.muted = !state.muted;
    applyVolume();
    paintVolume();
  }

  function setQueue(tracks) {
    const playing = state.queue[state.index];
    state.queue = Array.isArray(tracks) ? tracks.slice() : [];
    // Keep pointing at the playing track when the list changes around it.
    if (playing) {
      state.index = state.queue.findIndex((t) => Number(t.id) === Number(playing.id));
    }
    if (!playing) showIdle();
    if (state.queue.length) prepareYouTube();
  }

  /** Stop, and load a queue that hasn't started. */
  function loadQueue(tracks) {
    state.playToken++;
    state.pendingYtVideoId = null;
    stopActiveEngines('none');
    state.activeEngine = null;
    state.index = -1;
    state.queue = Array.isArray(tracks) ? tracks.slice() : [];
    setPlayButtonLabel(false);
    updateArtwork({});
    showIdle();
    setBanEnabled(false);
    if (state.queue.length) prepareYouTube();
  }

  /**
   * Create the YouTube player ahead of the first tap: phones only start sound from a tap when the
   * video is loaded during that tap, which needs a player that already exists.
   */
  function prepareYouTube() {
    if (state.ytPlayer || state.ytApiLoading) return;
    ensureYouTubeApi('');
  }

  // Player is always visible: before any song is chosen it invites to start the playlist.
  function showIdle() {
    if (!els.bar) return;
    const has = state.queue.length > 0;
    els.title.textContent = has ? 'Not playing' : 'No tracks';
    els.artist.textContent = has ? 'Press play to start the playlist' : '';
    els.source.textContent = '';
    updateSheetMeta(null);
    if (els.np && els.np.artist) els.np.artist.textContent = els.artist.textContent;
    updateProgressUi(0, 0);
  }

  function showBar() {
    if (els.bar) els.bar.classList.remove('hidden');
  }

  window.MuscaPlayer = {
    init: initDom,
    setQueue,
    playAt,
    next,
    prev,
    togglePlay,
    getCurrentIndex: () => state.index,
    getCurrentTrack: () => (state.index >= 0 ? state.queue[state.index] || null : null),
    blockTracks,
    loadQueue,
    restart: () => seek(0),
    getVolume: () => state.volume,
    setVolume,
    toggleMute,
    onPrev: (fn) => { state.onPrev = fn; },
    onTrackChange: (fn) => { state.onTrackChange = fn; },
    onResolveNeeded: (fn) => { state.onResolveNeeded = fn; },
    onUnplayable: (fn) => { state.onUnplayable = fn; },
    onRefused: (fn) => { state.onRefused = fn; },
    onSourceSwitched: (fn) => { state.onSourceSwitched = fn; },
    onPlayState: (fn) => { state.onPlayState = fn; },
    isPlaying: () => state.isPlaying,
    probeTracks,
    closeSheet,
    showBar,
  };
})();
