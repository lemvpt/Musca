(() => {
  const appState = {
    hasUsers: false,
    user: null,
    csrfToken: '',
    route: 'playlist',
    playlist: null,
    settingsTab: 'history',
    libTab: 'artists',
    libSort: 'tracks',
    servicesTab: 'jellyfin',
    libPage: 1,
    libQuery: '',
    libTimer: null,
    autoSyncAttempted: false,
    autoGenAttempted: false,
    isGenerating: false,
    seedBans: new Set(), // normalised names of artists excluded as seeds
    favs: { items: [], byKey: new Map(), loaded: false, sort: 'added_desc', perPage: 'all', page: 1 },
  };

  function csrf() {
    return appState.csrfToken || document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  async function api(url, options = {}) {
    const opts = { ...options };
    opts.headers = { ...(options.headers || {}) };
    if (opts.method && opts.method !== 'GET') {
      opts.headers['X-CSRF-Token'] = csrf();
      if (opts.body && typeof opts.body === 'object' && !(opts.body instanceof FormData)) {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(opts.body);
      }
    }
    const res = await fetch(url, opts);
    const data = await res.json().catch(() => ({ ok: false, error: 'Invalid server response' }));
    if (res.status === 401 && appState.user) {
      appState.user = null;
      renderAuthGate();
    }
    return { status: res.status, data };
  }

  function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, (m) => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;',
    }[m]));
  }

  function formatDuration(sec) {
    if (!sec || sec <= 0) return '—';
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${m}:${s < 10 ? '0' : ''}${s}`;
  }

  function formatDate(iso) {
    if (!iso) return 'Never';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    const pad = (n) => (n < 10 ? '0' + n : String(n));
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
  }

  /**
   * Relative time for the last 7 days, absolute local date/time beyond 7 days.
   */
  function formatLastGenerated(iso) {
    if (!iso) return 'Never';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;

    const diffSec = Math.floor((Date.now() - d.getTime()) / 1000);
    const sevenDays = 7 * 86400;

    if (diffSec < 0 || diffSec >= sevenDays) {
      return formatDate(iso);
    }
    if (diffSec < 60) {
      return 'just now';
    }
    if (diffSec < 3600) {
      const mins = Math.floor(diffSec / 60);
      return `${mins} ${mins === 1 ? 'minute' : 'minutes'} ago`;
    }
    if (diffSec < 86400) {
      const hrs = Math.floor(diffSec / 3600);
      return `${hrs} ${hrs === 1 ? 'hour' : 'hours'} ago`;
    }
    const days = Math.floor(diffSec / 86400);
    return `${days} ${days === 1 ? 'day' : 'days'} ago`;
  }

  // Total running time of the playable tracks, shown before the date the playlist was made.
  function renderPlaylistRuntime() {
    const el = document.getElementById('pl-runtime');
    if (!el) return;
    const pl = appState.playlist;
    const sec = pl ? visibleTracks(pl).filter((t) => !isUnplayable(t))
      .reduce((sum, t) => sum + Math.max(0, Number(t.duration_sec) || 0), 0) : 0;
    el.classList.toggle('hidden', sec <= 0);
    if (sec <= 0) return;
    // Hours and minutes, e.g. 01:32, or 00:47 under an hour.
    const mins = Math.round(sec / 60);
    const text = [Math.floor(mins / 60), mins % 60].map((n) => String(n).padStart(2, '0')).join(':');
    el.innerHTML = `${text}<span class="pl-sub-sep" aria-hidden="true">|</span>`;
    const hms = [Math.floor(sec / 3600), Math.floor(sec / 60) % 60, sec % 60].map((n) => String(n).padStart(2, '0')).join(':');
    el.title = `Total running time: ${hms}`;
  }

  function renderLastGeneratedLabel(iso) {
    const el = document.getElementById('pl-last-gen');
    if (!el) return;
    const formatted = formatLastGenerated(iso);
    el.textContent = formatted;
    el.title = iso ? `Generated ${formatDate(iso)}` : '';
  }

  const ICONS = {
    play: '<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M6 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 6 4.5z"/></svg>',
    pause: '<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><rect x="6" y="4.5" width="4" height="15" rx="1"/><rect x="14" y="4.5" width="4" height="15" rx="1"/></svg>',
    more: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5.5" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="12" cy="18.5" r="1.7"/></svg>',
    shuffle: '<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 3h5v5"/><path d="M4 20 21 3"/><path d="M21 16v5h-5"/><path d="M15 15l6 6"/><path d="M4 4l5 5"/></svg>',
    trash: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16"/><path d="M9.5 7V4.5h5V7"/><path d="M6.5 7l.9 12.2a1.5 1.5 0 0 0 1.5 1.3h6.2a1.5 1.5 0 0 0 1.5-1.3L17.5 7"/><path d="M10.25 11v5.5M13.75 11v5.5"/></svg>',
    remove: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6.5 6.5l11 11M17.5 6.5l-11 11"/></svg>',
    open: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>',
  };

  function showNotice(elId, msg) {
    const el = document.getElementById(elId);
    if (!el) return;
    if (!msg) {
      el.classList.add('hidden');
      el.textContent = '';
      return;
    }
    el.textContent = msg;
    el.classList.remove('hidden');
  }

  // Phones: the full-screen player covers the page's notice line, so player messages also
  // show as a short floating message, centred at the top of the screen.
  const isPhone = () => window.matchMedia('(max-width: 760px)').matches;
  let toastTimer = null;

  function playerNotice(msg, { sticky = false } = {}) {
    showNotice('pl-note', msg);
    showNotice('fav-note', msg);
    showNotice('shuf-note', msg);
    if (!isPhone()) return;
    let el = document.getElementById('toast');
    if (!el) {
      el = document.createElement('div');
      el.id = 'toast';
      el.className = 'toast hidden';
      el.setAttribute('role', 'status');
      el.setAttribute('aria-live', 'polite');
      document.body.appendChild(el);
    }
    clearTimeout(toastTimer);
    el.textContent = msg;
    el.classList.remove('hidden');
    if (!sticky) toastTimer = setTimeout(() => el.classList.add('hidden'), 4000);
  }

  // --- Bootstrap & Auth ---
  async function boot() {
    window.MuscaPlayer.init();
    window.MuscaPlayer.onTrackChange((idx, track, auto) => {
      shufTrackChanged(track, auto);
      highlightPlayingRow(idx);
      updateLidarrButtons();
      updateFavButtons();
    });
    window.MuscaPlayer.onPlayState(() => { updateRowToggles(); updateShufCard(); });
    window.MuscaPlayer.onResolveNeeded(async (track) => {
      if (track.fav_id) {
        const res = await api('api/favourites.php?action=resolve', { method: 'POST', body: { id: track.fav_id } });
        return res.data.ok && res.data.item ? favTrack(res.data.item) : null;
      }
      const { data } = await api('api/playlist.php?action=resolve_track', {
        method: 'POST',
        body: { id: track.id },
      });
      if (data.ok && data.track) {
        updateTrackRow(data.track);
        return data.track;
      }
      return null;
    });
    window.MuscaPlayer.onSourceSwitched((track, alt) => {
      if (track.fav_id) {
        api('api/favourites.php?action=set_source', { method: 'POST', body: { id: track.fav_id, source_id: alt.id } });
        return;
      }
      api('api/playlist.php?action=set_source', { method: 'POST', body: { id: track.id, source_id: alt.id } });
    });
    initBanPopover();
    initSeedPopover();
    initRowMenu();
    initFavourites();
    initLidarrButtons();
    initShuffle();
    initKeymap();
    window.MuscaPlayer.onRefused(() => {
      playerNotice("YouTube refused to play here (error 153): it couldn't tell which site is asking. Reload the page and try again.", { sticky: true });
    });
    window.MuscaPlayer.onUnplayable((track, reason) => {
      if (track.fav_id) {
        // A favourite is kept; it is only skipped this time.
        document.querySelectorAll(`#fav-list .track-row[data-track-id="${Number(track.id)}"]`).forEach(markRowUnplayable);
        playerNotice(`Skipped ${track.artist_name} — ${track.title}: it didn't play.`);
        return;
      }
      const own = (appState.playlist?.tracks || []).find((t) => Number(t.id) === Number(track.id));
      if (own) own.play_state = 'unplayable';
      document.querySelectorAll(`#pl-list .track-row[data-track-id="${Number(track.id)}"]`).forEach(markRowUnplayable);
      playerNotice(`Skipped unplayable track: ${track.artist_name} — ${track.title}. It won't be suggested again.`);
      api('api/playlist.php?action=report_unplayable', {
        method: 'POST',
        body: { id: track.id, reason: reason || 'Playback failed' },
      });
    });

    bindGlobalEvents();

    const { data } = await api('api/auth.php?action=me');
    appState.hasUsers = !!data.has_users;
    appState.user = data.user || null;
    if (data.csrf_token) appState.csrfToken = data.csrf_token;

    if (!appState.user) {
      renderAuthGate();
      return;
    }

    enterWorkspace();
  }

  function renderAuthGate() {
    document.getElementById('topbar').classList.add('hidden');
    document.getElementById('workspace').classList.add('hidden');
    document.getElementById('player-bar').classList.add('hidden');
    window.MuscaPlayer.closeSheet();
    document.body.classList.remove('is-admin');
    document.getElementById('auth-view').classList.remove('hidden');

    const subtitle = document.getElementById('auth-subtitle');
    const submit = document.getElementById('auth-submit');
    // Only the first-run setup needs an explanation; the normal login shows logo + name only.
    if (!appState.hasUsers) {
      subtitle.textContent = 'Create the initial administrator account.';
      subtitle.classList.remove('hidden');
      submit.textContent = 'Create Admin Account';
    } else {
      subtitle.textContent = '';
      subtitle.classList.add('hidden');
      submit.textContent = 'Sign in';
    }
  }

  function enterWorkspace() {
    document.getElementById('auth-view').classList.add('hidden');
    document.getElementById('topbar').classList.remove('hidden');
    document.getElementById('workspace').classList.remove('hidden');
    window.MuscaPlayer.showBar(); // always visible once signed in
    document.getElementById('user-label').textContent = appState.user.username;

    // Settings is open to everyone (Account / Sign out); admin-only sections are hidden by CSS.
    document.body.classList.toggle('is-admin', appState.user.role === 'admin');
    loadLidarrState();
    loadSeedBans();
    loadFavourites();
    loadKeymap();

    // Back from Google sign-in (?yt=...): open Services › Youtube and say how it went.
    const ytResult = new URLSearchParams(window.location.search).get('yt');
    if (ytResult) {
      history.replaceState(null, '', window.location.pathname);
      appState.settingsTab = 'youtube';
      appState.pendingSettingsNotice = {
        connected: 'YouTube account connected.',
        no_client: 'Enter the OAuth client ID and secret, then connect.',
        signed_out: 'Sign in to Musca as an admin, then connect again.',
        bad_state: 'The sign-in link expired. Connect again.',
        denied: 'Google sign-in was cancelled.',
        failed: 'Could not connect the YouTube account.',
      }[ytResult] || '';
      navigate('settings');
      return;
    }

    // Always open on the playlist, whatever page was open last time.
    navigate('playlist');
  }

  function navigate(route, opts = {}) {
    // The library now lives inside Settings; keep old #library links working.
    if (route === 'library') {
      appState.settingsTab = 'library';
      route = 'settings';
    }
    if (route !== appState.route) window.scrollTo(0, 0);
    appState.route = route;
    window.location.hash = route;

    document.querySelectorAll('.nav-link').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.route === route);
    });
    document.querySelectorAll('.view').forEach((v) => v.classList.add('hidden'));
    document.getElementById(`view-${route}`)?.classList.remove('hidden');

    // In Settings the header button becomes a home icon that goes back to the playlist.
    const navBtn = document.getElementById('nav-settings');
    if (navBtn) {
      const inSettings = route === 'settings';
      navBtn.dataset.route = inSettings ? 'playlist' : 'settings';
      navBtn.classList.remove('active');
      const label = inSettings ? 'Playlist' : 'Settings';
      navBtn.setAttribute('aria-label', label);
      navBtn.title = label;
      navBtn.querySelector('.nav-ico-home')?.classList.toggle('hidden', !inSettings);
      navBtn.querySelector('.nav-ico-settings')?.classList.toggle('hidden', inSettings);
    }

    // The heart opens the favourites; there it is filled and leads back to the playlist.
    const favBtn = document.getElementById('nav-favs');
    if (favBtn) {
      const inFavs = route === 'favourites';
      favBtn.dataset.route = inFavs ? 'playlist' : 'favourites';
      favBtn.classList.remove('active');
      favBtn.classList.toggle('is-on', inFavs);
      const label = inFavs ? 'Back to playlist' : 'Favourites';
      favBtn.setAttribute('aria-label', label);
      favBtn.title = label;
    }

    // Same for the shuffle icon.
    const shufBtn = document.getElementById('nav-shuffle');
    if (shufBtn) {
      const inShuffle = route === 'shuffle';
      shufBtn.dataset.route = inShuffle ? 'playlist' : 'shuffle';
      shufBtn.classList.remove('active');
      shufBtn.classList.toggle('is-on', inShuffle);
      const label = inShuffle ? 'Back to playlist' : 'Shuffle';
      shufBtn.setAttribute('aria-label', label);
      shufBtn.title = label;
    }

    if (opts.skipLoad) return;

    if (route === 'playlist') loadPlaylist();
    if (route === 'settings') loadSettings();
    if (route === 'favourites') loadFavourites();
    if (route === 'shuffle') loadShuffle();
  }

  function bindGlobalEvents() {
    document.getElementById('auth-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      showNotice('auth-error', '');
      const username = document.getElementById('auth-username').value.trim();
      const password = document.getElementById('auth-password').value;
      const action = appState.hasUsers ? 'login' : 'setup_admin';
      const { data } = await api(`api/auth.php?action=${action}`, {
        method: 'POST',
        body: { username, password },
      });
      if (!data.ok) {
        showNotice('auth-error', data.error || 'Authentication failed.');
        return;
      }
      appState.hasUsers = true;
      appState.user = data.user;
      if (data.csrf_token) appState.csrfToken = data.csrf_token;
      document.getElementById('auth-password').value = '';
      enterWorkspace();
    });

    document.getElementById('logout-btn').addEventListener('click', async () => {
      await api('api/auth.php?action=logout', { method: 'POST', body: {} });
      appState.user = null;
      renderAuthGate();
    });

    document.querySelectorAll('.nav-link').forEach((btn) => {
      btn.addEventListener('click', () => navigate(btn.dataset.route));
    });
    document.getElementById('brand-home').addEventListener('click', (e) => {
      e.preventDefault();
      navigate('playlist');
    });

    // Playlist controls
    initPlaylistPicker();
    document.getElementById('pl-play-all').addEventListener('click', () => {
      if (appState.playlist?.tracks?.length) {
        playShown(0);
      }
    });
    document.getElementById('pl-regenerate').addEventListener('click', () => generateRecommendations());
    document.getElementById('pl-sync-now').addEventListener('click', async () => {
      const ok = await triggerLibrarySync('pl-note');
      if (ok) {
        await loadPlaylist();
      }
    });
    document.getElementById('pl-go-settings').addEventListener('click', () => { appState.settingsTab = 'jellyfin'; navigate('settings'); });

    // Library controls
    document.getElementById('lib-sync-btn').addEventListener('click', async () => {
      await triggerLibrarySync('lib-notice');
      await loadLibrary();
    });
    document.querySelectorAll('[data-lib-tab]').forEach((tab) => {
      tab.addEventListener('click', () => {
        appState.libTab = tab.dataset.libTab;
        appState.libPage = 1;
        document.querySelectorAll('[data-lib-tab]').forEach((t) => t.classList.toggle('active', t === tab));
        loadLibrary();
      });
    });
    document.getElementById('lib-search').addEventListener('input', (e) => {
      clearTimeout(appState.libTimer);
      appState.libTimer = setTimeout(() => {
        appState.libQuery = e.target.value.trim();
        appState.libPage = 1;
        loadLibrary();
      }, 220);
    });
    document.getElementById('lib-prev').addEventListener('click', () => {
      if (appState.libPage > 1) {
        appState.libPage--;
        loadLibrary();
      }
    });
    document.getElementById('lib-next').addEventListener('click', () => {
      appState.libPage++;
      loadLibrary();
    });

    // Settings tabs
    document.querySelectorAll('[data-settings-tab]').forEach((tab) => {
      tab.addEventListener('click', () => showSettingsTab(tab.dataset.settingsTab));
    });
    document.querySelectorAll('[data-history-tab]').forEach((tab) => {
      tab.addEventListener('click', () => showHistoryTab(tab.dataset.historyTab));
    });
    document.getElementById('blacklist-clear')?.addEventListener('click', clearBlacklist);
    document.getElementById('blacklist-filter')?.addEventListener('change', () => renderBlacklist(appState.blacklistItems || []));

    // Settings controls
    document.getElementById('settings-form').addEventListener('submit', saveSettings);
    document.getElementById('test-jellyfin-btn').addEventListener('click', testJellyfin);
    document.getElementById('lidarr-test-btn').addEventListener('click', () => testLidarr(true));
    document.getElementById('yt-connect-btn').addEventListener('click', connectYouTube);
    document.getElementById('yt-disconnect-btn').addEventListener('click', disconnectYouTube);
    document.getElementById('pl-ytsend').addEventListener('click', () => {
      if (appState.playlist) sendToYouTube(appState.playlist.id);
    });
    document.getElementById('lastfm-sync-btn').addEventListener('click', syncLastFm);
    document.getElementById('diag-run').addEventListener('click', runDiagnostics);
    document.querySelectorAll('[data-logs-clear]').forEach((b) => {
      b.addEventListener('click', () => clearLogs(b.dataset.logsClear));
    });
    document.getElementById('lib-sort').addEventListener('change', (e) => {
      appState.libSort = e.target.value;
      appState.libPage = 1;
      loadLibrary();
    });

    document.getElementById('create-user-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const username = document.getElementById('nu-username').value.trim();
      const password = document.getElementById('nu-password').value;
      const role = document.getElementById('nu-role').value;
      const { data } = await api('api/auth.php?action=create_user', {
        method: 'POST',
        body: { username, password, role },
      });
      if (!data.ok) {
        showNotice('settings-notice', data.error || 'Could not create user.');
        return;
      }
      document.getElementById('nu-username').value = '';
      document.getElementById('nu-password').value = '';
      showNotice('settings-notice', `Added authorized user: ${username}`);
      loadUsers();
    });
  }

  // --- Playlist View ---
  function playlistNumber(p) {
    return p.history_index ? `#${String(p.history_index).padStart(2, '0')}` : '';
  }

  function playlistTitle(p) {
    return p.history_index ? `Daily Discovery #${Number(p.history_index)}` : (p.title || 'Daily Discovery');
  }

  function playlistDate(p) {
    const d = new Date(p.created_at);
    if (Number.isNaN(d.getTime())) return p.playlist_date || '';
    const pad = (n) => (n < 10 ? '0' + n : String(n));
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }

  /**
   * Playlist picker: a small custom dropdown. The button shows only the number; the menu lists
   * "number (bold) + date". The menu floats over the page, so opening it never moves other controls.
   */
  function renderPlaylistSelect(playlists, currentId) {
    const list = playlists || [];
    appState.playlists = list;
    const menu = document.getElementById('pl-picker-menu');
    const label = document.getElementById('pl-picker-label');
    const current = list.find((p) => Number(p.id) === Number(currentId)) || list[0];
    appState.pickerCurrent = current ? Number(current.id) : 0;
    label.innerHTML = current ? `<b>${escapeHtml(playlistNumber(current) || '#')}</b>` : 'None';
    // The 10 newest, plus the one on screen if it is older; the rest are in the archive.
    const shownList = list.slice(0, 10);
    if (current && !shownList.some((p) => Number(p.id) === Number(current.id))) shownList.push(current);
    const archive = '<li role="option" tabindex="-1" data-archive="1" class="pl-picker-archive">Archive…</li>';
    menu.innerHTML = list.length
      ? shownList.map((p) => {
        const sel = Number(p.id) === appState.pickerCurrent;
        return `<li role="option" tabindex="-1" data-id="${Number(p.id)}" aria-selected="${sel ? 'true' : 'false'}" class="${sel ? 'is-selected' : ''}">
            <b>${escapeHtml(playlistNumber(p))}</b><span>${escapeHtml(playlistDate(p))}</span>
          </li>`;
      }).join('') + archive
      : '<li class="pl-picker-empty">No playlists yet</li>';
  }

  function initPlaylistPicker() {
    const wrap = document.getElementById('pl-picker');
    const btn = document.getElementById('pl-picker-btn');
    const menu = document.getElementById('pl-picker-menu');
    const items = () => Array.from(menu.querySelectorAll('[role="option"]'));

    const open = () => {
      menu.classList.remove('hidden');
      btn.setAttribute('aria-expanded', 'true');
      const sel = menu.querySelector('.is-selected') || items()[0];
      if (sel) { sel.focus({ preventScroll: true }); sel.scrollIntoView({ block: 'nearest' }); }
    };
    const close = (focusBtn) => {
      if (menu.classList.contains('hidden')) return;
      menu.classList.add('hidden');
      btn.setAttribute('aria-expanded', 'false');
      if (focusBtn) btn.focus({ preventScroll: true });
    };
    const choose = (li) => {
      if (li.dataset.archive) {
        close(false);
        appState.settingsTab = 'history';
        appState.historyTab = 'playlists';
        navigate('settings');
        return;
      }
      const id = Number(li.dataset.id);
      close(true);
      if (id && id !== appState.pickerCurrent) loadPlaylist(id);
    };

    btn.addEventListener('click', () => (menu.classList.contains('hidden') ? open() : close(false)));
    btn.addEventListener('keydown', (e) => {
      // Only when reached with the keyboard: after a click the arrows are volume shortcuts.
      if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && btn.matches(':focus-visible')) { e.preventDefault(); open(); }
    });
    menu.addEventListener('click', (e) => {
      const li = e.target.closest('[role="option"]');
      if (li) choose(li);
    });
    menu.addEventListener('keydown', (e) => {
      const list = items();
      const i = list.indexOf(document.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); (list[i + 1] || list[i])?.focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); (list[i - 1] || list[i])?.focus(); }
      else if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); if (list[i]) choose(list[i]); }
      else if (e.key === 'Escape' || e.key === 'Tab') { close(e.key === 'Escape'); }
    });
    document.addEventListener('pointerdown', (e) => {
      if (!wrap.contains(e.target)) close(false);
    });
  }

  function renderPlaylistHeader(pl) {
    document.getElementById('pl-title').textContent = playlistTitle(pl);
    renderYouTubeButtons(pl);
    // Each seed opens a small dialog to stop (or resume) using that artist as a seed.
    const seedsHtml = (pl.seeds || []).map((name) => {
      const off = appState.seedBans.has(normalizeName(name));
      return `<button type="button" class="seed-link${off ? ' seed-off' : ''}" data-seed="${escapeHtml(name)}" aria-haspopup="dialog"`
        + ` title="${off ? 'Not used as a seed any more' : 'Seed artist: click to stop using it'}">${escapeHtml(name)}</button>`;
    }).join(', ');
    document.getElementById('pl-meta').innerHTML =
      `<div><span class="playlist-footer-label">Engine</span> ${escapeHtml(pl.engine_used || '—')}</div>`
      + (seedsHtml ? `<div><span class="playlist-footer-label">Seeds</span> ${seedsHtml}</div>` : '');
  }

  // Same as the server's App::normalizeText, so names match blacklist keys.
  function normalizeName(str) {
    return String(str || '').trim().toLowerCase()
      .replace(/[^\p{L}\p{N}\s]+/gu, ' ').replace(/\s+/gu, ' ').trim();
  }

  function setSeedBans(items) {
    appState.seedBans = new Set((items || []).filter((i) => i.kind === 'seed')
      .map((i) => String(i.item_key).slice('seed:'.length)));
  }

  async function loadSeedBans() {
    const { data } = await api('api/playlist.php?action=blacklist_list');
    if (!data.ok) return;
    setSeedBans(data.items);
    if (appState.playlist) renderPlaylistHeader(appState.playlist);
  }

  // Place a popover above (or below) the element that opened it, inside the window.
  function placePopover(pop, btn, alignRight) {
    const r = btn.getBoundingClientRect();
    const w = pop.offsetWidth;
    const h = pop.offsetHeight;
    const left = isPhone()
      ? Math.round((window.innerWidth - w) / 2)
      : Math.max(8, Math.min(window.innerWidth - w - 8, alignRight ? r.right - w : r.left));
    const top = r.top - h - 8 >= 8 ? r.top - h - 8 : r.bottom + 8;
    pop.style.left = `${left}px`;
    pop.style.top = `${top}px`;
  }

  // --- Seed popover: stop or resume using an artist as a seed for new playlists ---
  function initSeedPopover() {
    const pop = document.getElementById('seed-pop');
    const meta = document.getElementById('pl-meta');
    if (!pop || !meta) return;
    const action = pop.querySelector('[data-seed-action]');
    let anchor = null;
    let name = '';

    const close = () => {
      pop.classList.add('hidden');
      if (anchor) anchor.setAttribute('aria-expanded', 'false');
      anchor = null;
    };

    meta.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-seed]');
      if (!btn) return;
      e.stopPropagation();
      if (anchor === btn) { close(); return; }
      close();
      anchor = btn;
      name = btn.dataset.seed;
      const off = appState.seedBans.has(normalizeName(name));
      document.getElementById('seed-pop-title').textContent = name;
      document.getElementById('seed-pop-sub').textContent = off
        ? 'Not used as a seed for new playlists.'
        : 'Seed artist: new playlists are built from artists like this one.';
      action.textContent = off ? 'Use as seed again' : 'Don\u2019t use as seed';
      action.classList.toggle('btn-danger', !off);
      pop.classList.remove('hidden');
      btn.setAttribute('aria-expanded', 'true');
      placePopover(pop, btn, false);
      action.focus();
    });

    action.addEventListener('click', async () => {
      const n = name;
      const key = 'seed:' + normalizeName(n);
      const off = appState.seedBans.has(normalizeName(n));
      close();
      const { data } = off
        ? await api('api/playlist.php?action=blacklist_remove', { method: 'POST', body: { key } })
        : await api('api/playlist.php?action=seed_exclude', { method: 'POST', body: { name: n } });
      if (!data.ok) {
        playerNotice(data.error || 'Could not change this seed.');
        return;
      }
      if (off) appState.seedBans.delete(normalizeName(n));
      else appState.seedBans.add(normalizeName(n));
      appState.blacklistChanged = true;
      if (appState.playlist) renderPlaylistHeader(appState.playlist);
      playerNotice(off
        ? `${n} can be used as a seed again.`
        : `${n} won't be used as a seed for new playlists. Undo it in Settings › History › Blacklist.`);
    });

    document.addEventListener('pointerdown', (e) => {
      if (!anchor || pop.contains(e.target) || anchor.contains(e.target)) return;
      close();
    }, true);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && anchor) {
        const a = anchor;
        close();
        a.focus();
        e.stopPropagation();
      }
    }, true);
    window.addEventListener('resize', close);
  }

  // --- YouTube Music: copy playlists into the connected YouTube account ---
  function renderYouTubeButtons(pl) {
    const open = document.getElementById('pl-ytmusic');
    const send = document.getElementById('pl-ytsend');
    if (!open || !send) return;
    const ytId = pl?.yt_playlist_id || '';
    open.classList.toggle('hidden', !ytId);
    if (ytId) open.href = `https://music.youtube.com/playlist?list=${encodeURIComponent(ytId)}`;
    const hasTracks = visibleTracks(pl).some((t) => !isUnplayable(t));
    const sent = !!pl?.yt_synced_at;
    send.classList.toggle('hidden', !!(!appState.ytExport || sent || !hasTracks || appState.isGenerating || appState.ytSending));
  }

  /**
   * With sending on, a finished playlist made since sending was turned on goes to YouTube
   * once, whichever tab or user sees it first. The server refuses a second send.
   */
  function maybeAutoSend(pl) {
    if (!appState.ytExport || !pl || pl.yt_synced_at || appState.isGenerating) return;
    if ((pl.tracks || []).some((t) => t.play_state === 'pending')) return;
    if (!visibleTracks(pl).some((t) => !isUnplayable(t))) return;
    if (!appState.ytExportSince || String(pl.created_at || '') < appState.ytExportSince) return;
    appState.ytAutoTried = appState.ytAutoTried || new Set();
    if (appState.ytAutoTried.has(Number(pl.id))) return;
    appState.ytAutoTried.add(Number(pl.id));
    sendToYouTube(pl.id);
  }

  /** Sends (or updates) a playlist in YouTube, in steps of about a minute. */
  async function sendToYouTube(playlistId, { quiet = false, mode = 'send' } = {}) {
    if (appState.ytSending) return;
    appState.ytSending = true;
    const isCurrent = () => appState.playlist && Number(appState.playlist.id) === Number(playlistId);
    if (isCurrent()) renderYouTubeButtons(appState.playlist);
    if (!quiet) showNotice('pl-note', 'Sending the playlist to YouTube...');
    let res = null;
    let skipped = 0;
    try {
      for (let step = 0; step < 8; step++) {
        const { data } = await api('api/youtube.php?action=sync', { method: 'POST', body: { id: playlistId, mode } });
        res = data;
        skipped += Number(data.skipped || 0);
        if (data.yt_playlist_id && isCurrent()) appState.playlist.yt_playlist_id = data.yt_playlist_id;
        if (data.ok && data.done && mode === 'send' && isCurrent()) appState.playlist.yt_synced_at = 'sent';
        if (!data.ok || data.done) break;
        if (data.busy) {
          // Another tab is sending this playlist right now: wait for it.
          await new Promise((r) => setTimeout(r, 4000));
        } else if (!quiet) {
          showNotice('pl-note', `Sending the playlist to YouTube... ${data.added || 0} added so far`);
        }
      }
    } finally {
      appState.ytSending = false;
      if (isCurrent()) renderYouTubeButtons(appState.playlist);
    }
    if (!res) return;
    if (!res.ok) {
      showNotice('pl-note', `YouTube: ${String(res.error || 'could not send the playlist.').replace(/^YouTube:\s*/, '')}`);
    } else if (!res.done) {
      if (!quiet) showNotice('pl-note', 'The playlist is still being sent to YouTube. Reload in a few minutes to check.');
    } else if (!quiet) {
      showNotice('pl-note', res.already
        ? 'This playlist is already on YouTube. Open it with the YouTube Music button.'
        : `Playlist sent to YouTube${skipped ? ` (${skipped} song${skipped === 1 ? '' : 's'} YouTube wouldn't take, see Logs)` : ''}. Open it with the YouTube Music button.`);
    }
  }

  let playlistLoads = 0;
  async function loadPlaylist(playlistId = 0) {
    // Keep the generation progress line while a generation is running.
    if (!appState.isGenerating) showNotice('pl-note', '');
    const qs = playlistId ? `&id=${encodeURIComponent(playlistId)}` : '';
    const seq = ++playlistLoads;
    const { data } = await api(`api/playlist.php?action=today${qs}`);
    if (seq !== playlistLoads) return; // another playlist was asked for meanwhile
    if (!data.ok) {
      showNotice('pl-note', data.error || 'Failed to load playlist.');
      return;
    }

    renderLastGeneratedLabel(data.playlist?.created_at || data.last_generated_at || null);

    appState.ytExport = !!data.youtube_export;
    appState.ytExportSince = data.youtube_export_since || '';
    renderPlaylistSelect(data.playlists, data.playlist?.id);

    // Automatic weekly Jellyfin index refresh on visit (no cron required)
    if (data.needs_weekly_sync && !appState.autoSyncAttempted) {
      appState.autoSyncAttempted = true;
      runWeeklyAutoSync();
    }

    const empty = document.getElementById('pl-empty');
    const list = document.getElementById('pl-list');

    const hasPending = (data.playlist?.tracks || []).some((t) => t.play_state === 'pending');
    if (!data.playlist || (!visibleTracks(data.playlist).length && !hasPending)) {
      list.innerHTML = '';
      empty.classList.remove('hidden');
      renderYouTubeButtons(null);
      document.getElementById('pl-title').textContent = 'Daily Discovery';
      document.getElementById('pl-meta').textContent = data.library_count
        ? `${data.library_count} indexed tracks ready`
        : 'Library index is empty';
      document.getElementById('pl-empty-msg').textContent = data.library_count
        ? 'No playlist generated for this date yet. Click Generate to create one.'
        : 'Configure Jellyfin in Settings and sync your music library to start.';
      document.getElementById('pl-go-settings').classList.toggle('hidden', appState.user?.role !== 'admin');
      document.getElementById('pl-sync-now').classList.toggle('hidden', !data.jellyfin_configured && appState.user?.role === 'admin');
      maybeAutoGenerate(data);
      return;
    }

    showPlaylist(data.playlist);

    if (data.playlist.notes && !appState.isGenerating) {
      showNotice('pl-note', data.playlist.notes);
    }

    // The page was closed while new tracks were being tested: carry on testing them.
    if (hasPending && !appState.isGenerating) {
      runGeneration(async () => verifyAndFill(data.playlist));
      return;
    }
    maybeAutoSend(appState.playlist);
    maybeAutoGenerate(data);
  }

  // Automatic daily playlist generation on first visit of the day (no cron required).
  // Runs after the latest playlist is on screen, so a failure never leaves the page empty.
  function maybeAutoGenerate(data) {
    if (data.needs_daily_generation && !appState.isGenerating && !appState.autoGenAttempted) {
      appState.autoGenAttempted = true;
      generateRecommendations(true);
    }
  }

  async function runWeeklyAutoSync() {
    showNotice('pl-note', 'Weekly Jellyfin index refresh running in background...');
    const { data } = await api('api/library.php?action=sync', { method: 'POST', body: {} });
    if (data.ok) {
      showNotice('pl-note', `Weekly index updated: ${data.tracks} tracks across ${data.artists} artists.`);
    } else {
      showNotice('pl-note', `Weekly sync notice: ${data.error || 'Check Jellyfin settings.'}`);
    }
  }

  // --- Blacklist popover (player bar and Now Playing sheet) ---
  let openBanPopover = () => {};
  function initBanPopover() {
    const pop = document.getElementById('ban-pop');
    if (!pop) return;
    let anchor = null;
    let track = null;

    const close = () => {
      pop.classList.add('hidden');
      if (anchor) anchor.setAttribute('aria-expanded', 'false');
      anchor = null;
      track = null;
    };

    const open = (btn, t) => {
      track = t;
      if (!track) return;
      anchor = btn;
      document.getElementById('ban-pop-title').textContent = track.title || '';
      document.getElementById('ban-pop-artist').textContent = track.artist_name || '';
      pop.classList.remove('hidden');
      btn.setAttribute('aria-expanded', 'true');
      // Phones: centred across the screen. Desktop: right edges lined up with the button.
      placePopover(pop, btn, true);
      pop.querySelector('[data-ban-scope="track"]').focus();
    };

    ['p-ban', 'np-ban'].forEach((id) => {
      const btn = document.getElementById(id);
      if (!btn) return;
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        openBanPopover(btn, window.MuscaPlayer.getCurrentTrack());
      });
    });
    openBanPopover = (btn, t) => {
      if (anchor === btn) { close(); return; }
      close();
      open(btn, t);
    };

    pop.querySelectorAll('[data-ban-scope]').forEach((b) => {
      b.addEventListener('click', () => {
        const t = track;
        close();
        if (t) banTrack(t, b.dataset.banScope);
      });
    });

    document.addEventListener('pointerdown', (e) => {
      if (!anchor || pop.contains(e.target) || anchor.contains(e.target)) return;
      close();
    }, true);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && anchor) {
        const a = anchor;
        close();
        a.focus();
        e.stopPropagation();
      }
    }, true);
    window.addEventListener('resize', close);
  }

  /**
   * Disable a track or ban its artist. Playlist tracks go by id; songs played from the favourites
   * by artist and title. Banned tracks are greyed out and skipped, and taken off YouTube Music.
   */
  async function banTrack(t, scope) {
    const body = Number(t.id) > 0 ? { id: t.id, scope } : { artist: t.artist_name, title: t.title, scope };
    const { data } = await api('api/playlist.php?action=blacklist', { method: 'POST', body });
    if (!data.ok) {
      playerNotice(data.error || 'Could not blacklist this track.');
      return;
    }
    const ids = new Set((data.ids || []).map(Number));
    const cur = window.MuscaPlayer.getCurrentTrack();
    // The song being played is skipped too (also when it is a favourite).
    if (cur && favKey(cur.artist_name, cur.title) === favKey(t.artist_name, t.title)) ids.add(Number(cur.id));
    if (cur && scope === 'artist' && normalizeName(cur.artist_name) === normalizeName(t.artist_name)) ids.add(Number(cur.id));
    ids.add(Number(t.id));
    (appState.playlist?.tracks || []).forEach((x) => { if (ids.has(Number(x.id))) x.play_state = 'blocked'; });
    window.MuscaPlayer.blockTracks([...ids]);
    shufPurge(ids, t, scope);
    if (appState.playlist) renderPlaylistTracks(visibleTracks(appState.playlist));
    const yt = data.youtube || {};
    // A playlist that was busy being sent is pruned from here once the send lets go.
    (yt.busy || []).forEach((pid) => sendToYouTube(pid, { quiet: true, mode: 'prune' }));
    const fromYt = yt.removed ? ` Removed from YouTube Music too (${yt.removed}).` : '';
    playerNotice((scope === 'artist'
      ? `Banned ${t.artist_name}: none of their tracks will be suggested again.`
      : `Disabled ${t.artist_name} — ${t.title}: it won't be suggested again.`) + fromYt
      + (yt.error ? ` YouTube: ${String(yt.error).replace(/^YouTube:\s*/, '')}` : ''));
  }

  // --- Favourites ---
  const favKey = (artist, title) => `${normalizeName(artist)}::${normalizeName(title)}`;
  const isFavourite = (t) => !!t && appState.favs.byKey.has(favKey(t.artist_name, t.title));

  /** A favourite as a player track: its id is negative so it never matches a playlist track. */
  function favTrack(f) {
    return { ...f, id: -Number(f.id), fav_id: Number(f.id), play_state: 'ok' };
  }

  function setFavItems(items) {
    const favs = appState.favs;
    favs.items = items || [];
    favs.byKey = new Map(favs.items.map((f) => [favKey(f.artist_name, f.title), f]));
    favs.loaded = true;
  }

  async function loadFavourites() {
    const { data } = await api('api/favourites.php?action=list');
    if (!data.ok) return;
    setFavItems(data.items);
    favsChanged();
  }

  /** Repaint everything that shows favourites. */
  function favsChanged() {
    updateFavButtons();
    if (appState.route === 'favourites') renderFavourites();
    const panel = document.querySelector('[data-history-panel="favourites"]');
    if (panel && !panel.classList.contains('hidden')) renderFavouritesHistory();
  }

  /** Add or remove a song from the favourites. `t` is a playlist track, a favourite, or the playing track. */
  async function toggleFavourite(t) {
    if (!t) return;
    const existing = appState.favs.byKey.get(favKey(t.artist_name, t.title));
    if (existing) {
      const { data } = await api('api/favourites.php?action=remove', { method: 'POST', body: { id: existing.id } });
      if (!data.ok) { playerNotice(data.error || 'Could not remove the favourite.'); return; }
      setFavItems(appState.favs.items.filter((f) => f.id !== existing.id));
      playerNotice(`Removed ${t.artist_name} — ${t.title} from your favourites.`);
    } else {
      if (!(Number(t.id) > 0)) return;
      const { data } = await api('api/favourites.php?action=add', { method: 'POST', body: { track_id: t.id } });
      if (!data.ok || !data.item) { playerNotice(data.error || 'Could not add the favourite.'); return; }
      setFavItems([data.item, ...appState.favs.items.filter((f) => f.id !== data.item.id)]);
      playerNotice(`Added ${t.artist_name} — ${t.title} to your favourites.`);
    }
    favsChanged();
  }

  /** Heart buttons in the player bar and the Now Playing sheet follow the playing song. */
  function updateFavButtons() {
    const cur = window.MuscaPlayer.getCurrentTrack();
    ['p-fav', 'np-fav'].forEach((id) => paintFavButton(document.getElementById(id), cur));
    updateShufCard();
  }

  function paintFavButton(btn, t) {
    if (!btn) return;
    const on = isFavourite(t);
    btn.disabled = !t;
    btn.classList.toggle('is-on', on);
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    const label = on ? 'Remove from favourites' : 'Add to favourites';
    btn.setAttribute('aria-label', label);
    if (btn.id !== 'np-fav') btn.title = label;
  }

  const byText = (x, y) => normalizeName(x).localeCompare(normalizeName(y), undefined, { numeric: true });
  const FAV_SORTS = {
    added_desc: (a, b) => b.id - a.id,
    added_asc: (a, b) => a.id - b.id,
    artist: (a, b) => byText(a.artist_name, b.artist_name) || byText(a.title, b.title),
    title: (a, b) => byText(a.title, b.title) || byText(a.artist_name, b.artist_name),
    year_desc: (a, b) => (Number(b.release_year) || 0) - (Number(a.release_year) || 0) || b.id - a.id,
  };

  const sortedFavs = () => appState.favs.items.slice().sort(FAV_SORTS[appState.favs.sort] || FAV_SORTS.added_desc);

  function renderFavourites() {
    const favs = appState.favs;
    const all = sortedFavs();
    const per = favs.perPage === 'all' ? all.length || 1 : Number(favs.perPage);
    const pages = Math.max(1, Math.ceil(all.length / per));
    favs.page = Math.min(Math.max(1, favs.page), pages);
    const start = (favs.page - 1) * per;
    const shown = all.slice(start, start + per);

    const total = all.reduce((sum, f) => sum + Math.max(0, Number(f.duration_sec) || 0), 0);
    const mins = Math.round(total / 60);
    const runtime = total > 0 ? `${[Math.floor(mins / 60), mins % 60].map((n) => String(n).padStart(2, '0')).join(':')}<span class="pl-sub-sep" aria-hidden="true">|</span>` : '';
    document.getElementById('fav-sub').innerHTML = favs.loaded
      ? `${runtime}${all.length} ${all.length === 1 ? 'song' : 'songs'}` : '';
    document.getElementById('fav-play').disabled = !all.length;
    document.getElementById('fav-shuffle').disabled = !all.length;

    const list = document.getElementById('fav-list');
    const empty = document.getElementById('fav-empty');
    empty.classList.toggle('hidden', !favs.loaded || all.length > 0);
    const cur = window.MuscaPlayer.getCurrentTrack();
    const playingKey = cur ? favKey(cur.artist_name, cur.title) : '';
    list.innerHTML = shown.map((f, i) => {
      const t = favTrack(f);
      const idx = start + i;
      const d = new Date(f.created_at);
      const added = Number.isNaN(d.getTime()) ? '' : `Added ${d.toISOString().slice(0, 10)}`;
      return `
        <div class="track-row${playingKey && favKey(f.artist_name, f.title) === playingKey ? ' is-playing' : ''}" data-track-idx="${idx}" data-track-id="${t.id}" data-fav-id="${f.id}" data-key="${escapeHtml(favKey(f.artist_name, f.title))}" role="listitem" tabindex="0" aria-label="Play ${escapeHtml(f.title)} by ${escapeHtml(f.artist_name)}">
          <div class="track-idx"><span class="track-num">${String(idx + 1).padStart(2, '0')}</span><button type="button" class="row-toggle" tabindex="-1"></button></div>
          <div class="track-main">
            <div class="track-title">${escapeHtml(f.title)}</div>
            <div class="track-artist">${trackSubline(f)}</div>
          </div>
          <div class="track-reason">${added}</div>
          <div class="track-dur">${formatDuration(Number(f.duration_sec))}</div>
          <div class="track-actions">${rowMoreButton()}</div>
        </div>
      `;
    }).join('');
    bindTrackRows(list, (idx) => playFavourites(idx, false));

    const pager = document.getElementById('fav-pager');
    pager.classList.toggle('hidden', pages <= 1);
    document.getElementById('fav-page').textContent = `Page ${favs.page} of ${pages}`;
    document.getElementById('fav-prev').disabled = favs.page <= 1;
    document.getElementById('fav-next').disabled = favs.page >= pages;
  }

  /** Play the favourites in the shown order from `idx`, or all of them shuffled. */
  function playFavourites(idx, shuffle) {
    const tracks = sortedFavs().map(favTrack);
    if (!tracks.length) return;
    if (shuffle) {
      for (let i = tracks.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [tracks[i], tracks[j]] = [tracks[j], tracks[i]];
      }
    }
    window.MuscaPlayer.setQueue(tracks);
    appState.queuePlaylistId = 'favourites';
    window.MuscaPlayer.playAt(shuffle ? 0 : idx);
  }

  function initFavourites() {
    document.getElementById('fav-play')?.addEventListener('click', () => playFavourites(0, false));
    document.getElementById('fav-shuffle')?.addEventListener('click', () => playFavourites(0, true));
    document.getElementById('fav-sort')?.addEventListener('change', (e) => {
      appState.favs.sort = e.target.value;
      appState.favs.page = 1;
      renderFavourites();
    });
    document.getElementById('fav-per-page')?.addEventListener('change', (e) => {
      appState.favs.perPage = e.target.value;
      appState.favs.page = 1;
      renderFavourites();
    });
    const turn = (d) => {
      appState.favs.page += d;
      renderFavourites();
      document.getElementById('view-favourites').scrollIntoView({ block: 'start' });
    };
    document.getElementById('fav-prev')?.addEventListener('click', () => turn(-1));
    document.getElementById('fav-next')?.addEventListener('click', () => turn(1));
    ['p-fav', 'np-fav'].forEach((id) => {
      document.getElementById(id)?.addEventListener('click', (e) => {
        e.stopPropagation();
        toggleFavourite(window.MuscaPlayer.getCurrentTrack());
      });
    });
  }

  /** Favourites tab in Settings › History: a plain list with remove buttons and a CSV export. */
  function renderFavouritesHistory() {
    const list = document.getElementById('favs-history-list');
    const meta = document.getElementById('favs-history-meta');
    if (!list || !meta) return;
    const items = appState.favs.items;
    meta.textContent = items.length
      ? `${items.length} favourite ${items.length === 1 ? 'song' : 'songs'}, newest first`
      : 'Songs you mark with the heart, newest first.';
    if (!items.length) {
      list.innerHTML = '<div class="empty-state"><p class="muted">No favourites yet. Use the heart in the player, or the ••• menu on a song.</p></div>';
      return;
    }
    list.innerHTML = items.map((f) => {
      const d = new Date(f.created_at);
      const date = Number.isNaN(d.getTime()) ? '' : d.toISOString().slice(0, 10);
      return `
        <div class="blacklist-row">
          <div class="track-main">
            <div class="track-title">${escapeHtml(f.title)}</div>
            <div class="track-artist">${trackSubline(f)}</div>
          </div>
          <div class="history-date mono-sm">${date}</div>
          <div class="track-actions">
            <button type="button" class="btn btn-ghost btn-icon-sm history-delete" data-fav-remove="${Number(f.id)}" title="Remove from favourites" aria-label="Remove ${escapeHtml(f.title)} from favourites">${ICONS.trash}</button>
          </div>
        </div>
      `;
    }).join('');
    list.querySelectorAll('[data-fav-remove]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const f = appState.favs.items.find((x) => x.id === Number(btn.dataset.favRemove));
        btn.disabled = true;
        toggleFavourite(f);
      });
    });
  }

  // --- Shuffle: an endless queue of 20 songs from all playlists ---
  // items[0] is the large row: the song playing, or the first in line. Songs that leave the queue
  // (ended, skipped, removed, banned) are replaced at the bottom from a small reserve, so the new
  // row is there at once and can move in step with the others.
  const SHUF_SIZE = 20;
  const SHUF_RESERVE = 10;
  const shuf = {
    items: [], reserve: [], history: [], recent: [], total: 0,
    loaded: false, drawing: false, gen: 0, playedId: 0, back: false,
    rows: new Map(), anims: [], ghosts: [], animToken: 0, lastMove: 0,
  };
  const shufQueued = () => appState.queuePlaylistId === 'shuffle';
  /** The large row is the song in the player (playing or paused). */
  const shufIsCurrent = () => shufQueued() && !!shuf.items[0] && currentTrackId() === Number(shuf.items[0].id);

  function shufTake() {
    const have = new Set(shuf.items.map((t) => Number(t.id)));
    while (shuf.items.length < SHUF_SIZE && shuf.reserve.length) {
      const t = shuf.reserve.shift();
      if (!have.has(Number(t.id))) shuf.items.push(t);
    }
  }

  /** Top the queue up to 20 now, and the reserve behind it in the background. */
  async function shufFill() {
    shufTake();
    if (shuf.drawing || shuf.reserve.length > SHUF_RESERVE / 2) return;
    const gen = shuf.gen;
    shuf.drawing = true;
    try {
      const { data } = await api('api/shuffle.php?action=draw', {
        method: 'POST',
        body: {
          count: SHUF_SIZE - shuf.items.length + SHUF_RESERVE - shuf.reserve.length,
          queued: [...shuf.items, ...shuf.reserve].map((t) => t.id),
          recent: shuf.recent,
        },
      });
      if (gen !== shuf.gen) return; // reshuffled meanwhile
      if (!data.ok) { playerNotice(data.error || 'Could not load songs to shuffle.'); return; }
      shuf.total = Number(data.total) || 0;
      shuf.loaded = true;
      const have = new Set([...shuf.items, ...shuf.reserve].map((t) => Number(t.id)));
      shuf.reserve.push(...(data.tracks || []).filter((t) => !have.has(Number(t.id))));
      const before = shuf.items.length;
      shufTake();
      if (shuf.items.length !== before) {
        shufSync();
        renderShuffle({ added: true });
      } else {
        renderShuffleHead();
      }
    } catch (_) {
      if (gen === shuf.gen) playerNotice('Could not load songs to shuffle. Check the connection.');
    } finally {
      if (gen === shuf.gen) shuf.drawing = false;
    }
  }

  /** Give the player the queue as it is now; the song being played keeps playing. */
  function shufSync() {
    if (shufQueued()) window.MuscaPlayer.setQueue(shuf.items);
  }

  function shufRemember(tracks) {
    shuf.recent = [...shuf.recent, ...tracks.map((t) => Number(t.id))].slice(-100);
  }

  async function loadShuffle() {
    showNotice('shuf-note', '');
    renderShuffle();
    if (!shuf.items.length) await shufFill();
    // Nothing chosen yet: the player's play button starts the shuffle from this page.
    if (appState.route === 'shuffle' && !window.MuscaPlayer.getCurrentTrack() && shuf.items.length) {
      appState.queuePlaylistId = 'shuffle';
      shufSync();
    }
  }

  function shufPlay(k) {
    if (!shuf.items[k]) return;
    if (k === 0 && shufIsCurrent()) { window.MuscaPlayer.togglePlay(); return; }
    appState.queuePlaylistId = 'shuffle';
    shufSync();
    window.MuscaPlayer.playAt(k);
    const list = document.getElementById('shuf-list');
    if (k > 0 && list.getBoundingClientRect().top < 0) {
      window.scrollTo({ top: 0, behavior: reducedMotion() ? 'auto' : 'smooth' });
    }
  }

  /** The player started a song: it goes to the top, and what was before it leaves the queue. */
  function shufTrackChanged(track, auto) {
    if (!shufQueued()) { renderShuffle(); return; }
    const k = shuf.items.findIndex((t) => Number(t.id) === Number(track.id));
    if (k < 0) return;
    if (shuf.items[k] !== track) Object.assign(shuf.items[k], track); // a source was just found for it
    const back = shuf.back;
    shuf.back = false;
    if (k > 0) {
      const gone = shuf.items.splice(0, k);
      if (Number(gone[0].id) === shuf.playedId && !isUnplayable(gone[0])) {
        shuf.history = [...shuf.history, gone[0]].slice(-50);
      }
      shufRemember(gone);
      shuf.items = shuf.items.filter((t, i) => i === 0 || !isUnplayable(t));
      shufFill();
      shufSync();
    }
    shuf.playedId = Number(track.id);
    renderShuffle(back ? { shift: -1 } : { shift: k, auto });
  }

  /** Previous: the last song played comes back to the top, and the bottom one waits in the reserve. */
  function shufPrev() {
    if (!shufQueued() || !window.MuscaPlayer.getCurrentTrack()) return false;
    const t = shuf.history.pop();
    if (!t) { window.MuscaPlayer.restart(); return true; }
    shuf.items = [t, ...shuf.items.filter((x) => Number(x.id) !== Number(t.id))];
    shuf.reserve = shuf.reserve.filter((x) => Number(x.id) !== Number(t.id));
    shuf.reserve.unshift(...shuf.items.splice(SHUF_SIZE));
    shuf.back = true;
    shufSync();
    window.MuscaPlayer.playAt(0);
    return true;
  }

  function shufRemove(id) {
    const k = shuf.items.findIndex((t) => Number(t.id) === Number(id));
    if (k < 1) return;
    shufRemember(shuf.items.splice(k, 1));
    shufFill();
    shufSync();
    renderShuffle({ removed: k });
  }

  async function reshuffle() {
    const wasPlaying = shufIsCurrent() && window.MuscaPlayer.isPlaying();
    shufRemember(shuf.items);
    Object.assign(shuf, { items: [], reserve: [], history: [], playedId: 0, drawing: false, gen: shuf.gen + 1 });
    const gen = shuf.gen;
    document.getElementById('shuf-reshuffle').disabled = true;
    await shufFill();
    if (gen !== shuf.gen || !shuf.items.length) { renderShuffle(); return; }
    if (shufQueued()) {
      if (wasPlaying) {
        shufSync();
        window.MuscaPlayer.playAt(0);
      } else {
        window.MuscaPlayer.loadQueue(shuf.items);
      }
    }
    renderShuffle();
    updateFavButtons();
    updateLidarrButtons();
  }

  /** A song was disabled or an artist banned somewhere: they leave the queue. */
  function shufPurge(ids, t, scope) {
    const hit = (x) => ids.has(Number(x.id)) || (scope === 'artist'
      ? normalizeName(x.artist_name) === normalizeName(t.artist_name)
      : favKey(x.artist_name, x.title) === favKey(t.artist_name, t.title));
    shuf.reserve = shuf.reserve.filter((x) => !hit(x));
    shuf.history = shuf.history.filter((x) => !hit(x));
    if (!shuf.items.some(hit)) return;
    shuf.items.forEach((x) => { if (hit(x)) x.play_state = 'blocked'; });
    // The player may already be moving on to a song further down; then it becomes the top one itself.
    const cur = shufQueued() ? currentTrackId() : 0;
    const waiting = cur > 0 && shuf.items.findIndex((x) => Number(x.id) === cur) > 0;
    const top = shuf.items[0];
    shuf.items = shuf.items.filter((x, i) => !hit(x) || (waiting && i === 0));
    shufFill();
    shufSync();
    renderShuffle(shuf.items[0] === top ? {} : { shift: 1 });
  }

  // Markup ------------------------------------------------------------------------------------------
  function trackArt(t) {
    let url = t.artwork_url || '';
    if (!url && /^(ytmusic|youtube)$/.test(t.source_type || '') && t.source_id) {
      url = `https://i.ytimg.com/vi/${encodeURIComponent(t.source_id)}/hqdefault.jpg`;
    }
    // YouTube's large thumbnails have black bars; the small one doesn't.
    const bars = /ytimg\.com\/vi\/[^/]+\/(hq|sd)default/.test(url);
    return { small: bars ? url.replace(/\/(hq|sd)default/, '/mqdefault') : url, large: url, bars };
  }

  const artImg = (url, cls = '') => (url ? `<img class="${cls}" src="${escapeHtml(url)}" alt="" decoding="async" draggable="false">` : '');

  function shufRowNode(t) {
    const row = document.createElement('div');
    row.className = 'track-row shuf-row';
    row.dataset.trackId = t.id;
    row.setAttribute('role', 'listitem');
    row.tabIndex = 0;
    row.setAttribute('aria-label', `Play ${t.title} by ${t.artist_name}`);
    row.innerHTML = `
      <div class="track-idx"><span class="track-num"></span></div>
      <div class="shuf-thumb">${artImg(trackArt(t).small)}</div>
      <div class="track-main">
        <div class="track-title">${escapeHtml(t.title)}</div>
        <div class="track-artist">${trackSubline(t)}</div>
      </div>
      <div class="track-reason">${escapeHtml(t.recommendation_reason || '')}</div>
      <div class="track-dur">${formatDuration(Number(t.duration_sec))}</div>
      <div class="track-actions">${rowMoreButton()}<button type="button" class="btn btn-ghost btn-icon-sm shuf-remove" title="Remove from the queue" aria-label="Remove ${escapeHtml(t.title)} from the queue">${ICONS.remove}</button></div>`;
    return row;
  }

  function shufCardNode(t) {
    const art = trackArt(t);
    const line = (label, value) => (value ? `<div class="shuf-line"><span>${label}</span>${escapeHtml(value)}</div>` : '');
    const from = [Number(t.playlist_number) ? `Daily Discovery #${Number(t.playlist_number)}` : '', t.recommendation_reason || '']
      .filter(Boolean).join(' · ');
    const btn = (id, cls) => {
      const svg = document.getElementById(id).innerHTML;
      return `<button type="button" class="btn btn-ghost btn-icon ${cls}">${svg}</button>`;
    };
    const card = document.createElement('div');
    card.className = 'shuf-card';
    card.dataset.trackId = t.id;
    card.setAttribute('role', 'listitem');
    card.innerHTML = `
      <div class="shuf-art">${artImg(art.small)}${art.large !== art.small ? artImg(art.large, `shuf-art-lg${art.bars ? ' is-letterboxed' : ''}`) : ''}
        <button type="button" class="shuf-toggle"></button>
      </div>
      <div class="shuf-info">
        <div class="shuf-title">${escapeHtml(t.title)}</div>
        <div class="shuf-artist">${escapeHtml(t.artist_name)}</div>
        <div class="shuf-more">
          ${line('Album', t.album_name)}
          ${line('Year', Number(t.release_year) > 0 ? String(Number(t.release_year)) : '')}
          ${line('Length', Number(t.duration_sec) > 0 ? formatDuration(Number(t.duration_sec)) : '')}
          ${line('From', from)}
        </div>
      </div>
      <div class="shuf-actions">${btn('p-fav', 'fav-btn')}${btn('p-lidarr', 'lidarr-btn admin-only')}${btn('p-ban', 'ban-btn')}</div>`;
    const lg = card.querySelector('.shuf-art-lg');
    if (lg) {
      const show = () => lg.classList.add('is-in');
      if (lg.complete && lg.naturalWidth) show();
      else lg.addEventListener('load', show, { once: true });
    }
    card.querySelector('.ban-btn').setAttribute('aria-haspopup', 'dialog');
    return card;
  }

  /** Play state and button states of the large row. */
  function updateShufCard() {
    const t = shuf.items[0];
    const card = document.querySelector('#shuf-list > .shuf-card:not(.shuf-ghost)');
    if (!t || !card) return;
    const current = shufIsCurrent();
    const playing = current && window.MuscaPlayer.isPlaying();
    card.classList.toggle('is-playing', current);
    card.classList.toggle('is-paused', !playing);
    const toggle = card.querySelector('.shuf-toggle');
    const want = playing ? 'pause' : 'play';
    if (toggle.dataset.icon !== want) {
      toggle.dataset.icon = want;
      toggle.innerHTML = ICONS[want];
      toggle.title = playing ? 'Pause' : 'Play';
      toggle.setAttribute('aria-label', `${toggle.title} ${t.title}`);
    }
    paintFavButton(card.querySelector('.fav-btn'), t);
    paintLidarrButton(card.querySelector('.lidarr-btn'), t.artist_name || '');
    const ban = card.querySelector('.ban-btn');
    ban.title = 'Blacklist';
    ban.setAttribute('aria-label', 'Blacklist this track');
  }

  function renderShuffleHead() {
    const sec = shuf.items.reduce((sum, t) => sum + Math.max(0, Number(t.duration_sec) || 0), 0);
    const mins = Math.round(sec / 60);
    const run = [Math.floor(mins / 60), mins % 60].map((n) => String(n).padStart(2, '0')).join(':');
    document.getElementById('shuf-sub').innerHTML = shuf.items.length
      ? `${run}<span class="pl-sub-sep" aria-hidden="true">|</span>${shuf.items.length} of ${shuf.total} songs from all playlists` : '';
    document.getElementById('shuf-empty').classList.toggle('hidden', !shuf.loaded || shuf.items.length > 0);
    document.getElementById('shuf-play').disabled = !shuf.items.length;
    document.getElementById('shuf-reshuffle').disabled = !shuf.items.length;
  }

  // Motion ------------------------------------------------------------------------------------------
  // One event, one clock: every part below shares the same duration and curve, so the edge of the
  // blind, the growing row under it and the rows behind stay glued together on every frame.
  const SHUF_EASE = 'cubic-bezier(0.77, 0, 0.175, 1)';
  const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /** Jump to the end of whatever is moving, so a new change always starts from a settled list. */
  function shufSettle() {
    shuf.animToken++;
    shuf.anims.forEach((a) => a.cancel());
    shuf.ghosts.forEach((g) => g.remove());
    shuf.anims = [];
    shuf.ghosts = [];
    document.getElementById('shuf-list').classList.remove('is-moving');
  }

  function renderShuffle(move = {}) {
    renderShuffleHead();
    const list = document.getElementById('shuf-list');
    shufSettle();

    // Skipping quickly: the songs just change, only a single change is animated.
    const now = performance.now();
    const moving = !!(move.shift || move.removed);
    const rushed = moving && now - shuf.lastMove < 450;
    if (moving) shuf.lastMove = now;
    const visible = appState.route === 'shuffle' && !document.hidden;
    const animate = visible && !rushed && list.childElementCount > 0 && (moving || move.added);

    // Where things are now.
    const oldCard = list.querySelector('.shuf-card');
    const oldRows = [...list.querySelectorAll('.shuf-row')];
    const base = list.getBoundingClientRect();
    const place = (el, from) => {
      const r = el.getBoundingClientRect();
      return { x: r.left - from.left, y: r.top - from.top, w: r.width, h: r.height };
    };
    const top = shuf.items[0];
    const cardChanges = !top || !oldCard || Number(oldCard.dataset.trackId) !== Number(top.id);
    const source = top && cardChanges ? shuf.rows.get(Number(top.id)) : null;
    let from = null;
    if (animate && move.shift > 0 && oldCard && source && source.isConnected) {
      const r = source.getBoundingClientRect();
      from = {
        H: oldCard.offsetHeight, h: source.offsetHeight, y: r.top - base.top,
        art: place(source.querySelector('.shuf-thumb'), r),
        title: place(source.querySelector('.track-title'), r),
        artist: place(source.querySelector('.track-artist'), r),
      };
    }
    const oldTops = new Map(oldRows.map((r) => [r, r.offsetTop]));

    // The list as it is now; rows that stay keep their elements.
    const nodes = [];
    const rows = new Map();
    if (top) nodes.push(cardChanges ? shufCardNode(top) : oldCard);
    shuf.items.slice(1).forEach((t, i) => {
      const id = Number(t.id);
      const row = shuf.rows.get(id) || shufRowNode(t);
      row.dataset.trackIdx = i + 1;
      row.querySelector('.track-num').textContent = String(i + 2).padStart(2, '0');
      rows.set(id, row);
      nodes.push(row);
    });
    shuf.rows = rows;
    const focused = document.activeElement;
    list.replaceChildren(...nodes);
    if (focused && focused !== document.activeElement && list.contains(focused)) focused.focus({ preventScroll: true });
    updateShufCard();
    if (!animate) return;

    const fresh = nodes.filter((n) => n.classList.contains('shuf-row') && !oldTops.has(n));
    if (reducedMotion()) {
      // Nothing travels: what is new just fades in.
      const shown = cardChanges && nodes[0] ? [nodes[0], ...fresh] : fresh;
      shuf.anims = shown.map((n) => n.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 200, easing: 'ease-out' }));
      return;
    }

    const card = nodes[0];
    const dur = move.auto ? 640 : 440;
    const anims = [];
    const run = (el, frames, opts = {}) => {
      const a = el.animate(frames, { duration: dur, easing: SHUF_EASE, fill: 'both', ...opts });
      anims.push(a);
      return a;
    };
    const ghost = (el, y, z) => {
      el.classList.add('shuf-ghost');
      el.setAttribute('aria-hidden', 'true');
      el.inert = true;
      el.style.cssText = `top:${y}px;z-index:${z}`;
      list.append(el);
      shuf.ghosts.push(el);
      return el;
    };
    const roller = (a, b, H) => {
      const el = document.createElement('div');
      el.className = 'shuf-roller';
      ghost(el, 0, 5);
      run(el, [{ transform: `translateY(${a * H - 14}px)` }, { transform: `translateY(${b * H - 14}px)` }]);
      run(el, [{ opacity: 0 }, { opacity: 1, offset: 0.2 }, { opacity: 1, offset: 0.8 }, { opacity: 0 }], { easing: 'linear' });
    };
    const slide = (el, dy) => run(el, [{ transform: `translateY(${dy}px)` }, { transform: 'none' }]);

    list.classList.add('is-moving');

    if (from) {
      // The rows move up by as many rows as left the queue.
      const { H, h } = from;
      const rise = from.y - H + h;
      // Resting places in the new row, measured before anything starts moving.
      const cardBox = card.getBoundingClientRect();
      const ends = new Map(['.shuf-art', '.shuf-title', '.shuf-artist']
        .map((sel) => [sel, place(card.querySelector(sel), cardBox)]));
      // Lead: the old large row rolls up like a blind...
      const old = ghost(oldCard, 0, 2);
      run(old, [{ clipPath: 'inset(0 0 0 0)' }, { clipPath: 'inset(0 0 100% 0)' }]);
      roller(1, 0, H);
      // ...while the next one opens upwards right behind it, from its own row to the full size.
      card.style.zIndex = 3;
      run(card, [
        { transform: `translateY(${rise}px)`, clipPath: `inset(${H - h}px 0 0 0)` },
        { transform: 'none', clipPath: 'inset(0 0 0 0)' },
      ]);
      const look = getComputedStyle(card);
      run(card, [
        { backgroundColor: '#080808', borderBottomColor: '#222222' },
        { backgroundColor: look.backgroundColor, borderBottomColor: look.borderBottomColor },
      ]);
      // Cover, title and artist travel from their place in the small row, growing on the way.
      const morph = (sel, src, scaleOf) => {
        const el = card.querySelector(sel);
        const end = ends.get(sel);
        const scale = scaleOf(el, end);
        const y = H - h + src.y - end.y + (src.h - end.h * scale) / 2;
        run(el, [{ transform: `translate(${src.x - end.x}px, ${y}px) scale(${scale})` }, { transform: 'none' }]);
        return el;
      };
      const fontRatio = (px) => (el) => px / parseFloat(getComputedStyle(el).fontSize);
      morph('.shuf-art', from.art, (el, end) => from.art.w / end.w);
      const title = morph('.shuf-title', from.title, fontRatio(14));
      const artist = morph('.shuf-artist', from.artist, fontRatio(12));
      run(title, [{ color: '#f2f2f2' }, { color: getComputedStyle(title).color }]);
      run(artist, [{ color: '#8a8a8a' }, { color: getComputedStyle(artist).color }]);
      // Decoration only fades: the extra lines and buttons, once there is room for them.
      card.querySelectorAll('.shuf-more, .shuf-actions, .shuf-toggle').forEach((el) => {
        run(el, [{ opacity: 0 }, {}], { delay: dur * 0.5, duration: dur * 0.5, easing: 'ease-out', fill: 'backwards' });
      });
      // What only the small row had (number, length, buttons) goes at once.
      ghost(source, from.y, 4).classList.add('shuf-ghost-rest');
      run(source, [{ opacity: 1 }, { opacity: 0 }], { duration: 140, easing: 'ease-out' });
      // Skipped rows are wiped over by the opening row.
      oldRows.forEach((r) => {
        if (r === source || r.isConnected) return;
        const y = oldTops.get(r);
        run(ghost(r, y, 1), [{ transform: 'none' }, { transform: `translateY(${-Math.min(y, rise + H - h)}px)` }]);
      });
      nodes.slice(1).forEach((n) => slide(n, rise));
    } else if (move.shift === -1 && oldCard && cardChanges) {
      // Previous: the same movement played backwards.
      const H = oldCard.offsetHeight || card.offsetHeight;
      const h = nodes[1] ? nodes[1].offsetHeight : 0;
      card.style.zIndex = 3;
      run(card, [{ clipPath: 'inset(0 0 100% 0)' }, { clipPath: 'inset(0 0 0 0)' }]);
      roller(0, 1, card.offsetHeight);
      const old = ghost(oldCard, 0, 2);
      run(old, [
        { transform: 'none', clipPath: 'inset(0 0 0 0)' },
        { transform: `translateY(${h}px)`, clipPath: `inset(${Math.max(0, card.offsetHeight - h)}px 0 0 0)` },
      ]);
      run(old, [{ opacity: 1 }, { opacity: 0 }], { delay: dur * 0.5, duration: dur * 0.5, easing: 'ease-out' });
      nodes.slice(1).forEach((n) => slide(n, -h));
      if (!H) shufSettle();
    } else if (move.removed) {
      const gone = oldRows.find((r) => !r.isConnected);
      const h = gone ? oldRows.length && nodes[1] ? nodes[1].offsetHeight : 0 : 0;
      if (gone) {
        ghost(gone, oldTops.get(gone), 0);
        run(gone, [{ opacity: 1 }, { opacity: 0 }], { duration: 160, easing: 'ease-out' });
      }
      nodes.slice(Math.max(1, move.removed)).forEach((n) => slide(n, h)
        .effect.updateTiming({ duration: 260, easing: 'cubic-bezier(0.23, 1, 0.32, 1)' }));
    }
    // New at the bottom.
    fresh.forEach((n) => run(n, [{ opacity: 0 }, { opacity: 1 }], { easing: 'ease-out', duration: move.removed ? 260 : dur }));

    shuf.anims = anims;
    const token = shuf.animToken;
    Promise.allSettled(anims.map((a) => a.finished)).then(() => {
      if (token !== shuf.animToken) return;
      shufSettle();
      if (card) card.style.zIndex = '';
    });
  }

  function initShuffle() {
    const list = document.getElementById('shuf-list');
    window.MuscaPlayer.onPrev(shufPrev);
    document.getElementById('shuf-play').addEventListener('click', () => {
      if (!(shufIsCurrent() && window.MuscaPlayer.isPlaying())) shufPlay(0);
    });
    document.getElementById('shuf-reshuffle').addEventListener('click', reshuffle);
    list.addEventListener('click', (e) => {
      const row = e.target.closest('.shuf-row');
      if (row) {
        if (e.target.closest('.shuf-remove')) {
          const k = Number(row.dataset.trackIdx);
          const byKey = e.detail === 0;
          shufRemove(row.dataset.trackId);
          if (byKey) list.querySelector(`.shuf-row[data-track-idx="${k}"] .shuf-remove`)?.focus();
        } else if (!e.target.closest('a, button')) {
          shufPlay(Number(row.dataset.trackIdx));
        }
        return;
      }
      if (!e.target.closest('.shuf-card')) return;
      const t = shuf.items[0];
      const btn = e.target.closest('button');
      if (!btn || btn.classList.contains('shuf-toggle')) shufPlay(0);
      else if (btn.classList.contains('fav-btn')) toggleFavourite(t);
      else if (btn.classList.contains('lidarr-btn')) addArtistToLidarr(t.artist_name);
      else if (btn.classList.contains('ban-btn')) openBanPopover(btn, t);
    });
    list.addEventListener('keydown', (e) => {
      if (!e.target.classList.contains('shuf-row') || (e.key !== 'Enter' && e.key !== ' ')) return;
      e.preventDefault();
      shufPlay(Number(e.target.dataset.trackIdx));
    });
  }

  // --- Keyboard shortcuts ---
  const KEY_ACTIONS = [
    ['playpause', 'Play / pause', ' ', () => window.MuscaPlayer.togglePlay()],
    ['next', 'Next song', 'ArrowRight', () => window.MuscaPlayer.next()],
    ['prev', 'Previous song', 'ArrowLeft', () => window.MuscaPlayer.prev()],
    ['vol_up', 'Volume up', 'ArrowUp', () => window.MuscaPlayer.setVolume(window.MuscaPlayer.getVolume() + 5)],
    ['vol_down', 'Volume down', 'ArrowDown', () => window.MuscaPlayer.setVolume(window.MuscaPlayer.getVolume() - 5)],
    ['mute', 'Mute / unmute', 'm', () => window.MuscaPlayer.toggleMute()],
    ['pl_newer', 'Newer playlist', 'PageUp', () => stepPlaylist(-1)],
    ['pl_older', 'Older playlist', 'PageDown', () => stepPlaylist(1)],
    ['ban', 'Ban the artist playing', 'b', () => {
      const t = window.MuscaPlayer.getCurrentTrack();
      if (t) banTrack(t, 'artist');
      else playerNotice('Play a song first, then ban its artist.');
    }],
    ['add', 'Add the artist playing to Lidarr', '+', () => {
      const t = window.MuscaPlayer.getCurrentTrack();
      if (!t) playerNotice('Play a song first, then add its artist.');
      else if (!lidarrState.configured) playerNotice('Lidarr is not connected, so the artist was not added.');
      else if (lidarrState.artists.has(normName(t.artist_name))) playerNotice(`${t.artist_name} is already in Lidarr.`);
      else addArtistToLidarr(t.artist_name);
    }],
  ];
  const SCROLL_KEYS = ['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'];
  const keymap = { custom: {}, capture: null };
  const keyOf = (name) => keymap.custom[name] ?? KEY_ACTIONS.find((a) => a[0] === name)[2];
  const normKey = (e) => (e.key.length === 1 ? e.key.toLowerCase() : e.key);
  const KEY_LABELS = {
    ' ': 'Space', ArrowUp: '↑', ArrowDown: '↓', ArrowLeft: '←', ArrowRight: '→', PageUp: 'Page Up', PageDown: 'Page Down', '': 'None',
  };
  const keyLabel = (k) => KEY_LABELS[k] ?? (k.length === 1 ? k.toUpperCase() : k);

  /** Page Up / Page Down go through the playlists in the order of the dropdown (newest first). */
  function stepPlaylist(dir) {
    const list = appState.playlists || [];
    if (appState.route !== 'playlist') { navigate('playlist', { skipLoad: !!appState.playlist }); return; }
    const i = list.findIndex((p) => Number(p.id) === Number(appState.pickerCurrent));
    const to = list[i + dir];
    if (i < 0 || !to) return;
    appState.pickerCurrent = Number(to.id);
    document.getElementById('pl-picker-label').innerHTML = `<b>${escapeHtml(playlistNumber(to) || '#')}</b>`;
    window.scrollTo(0, 0);
    loadPlaylist(Number(to.id));
  }

  function onShortcut(e) {
    if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey || e.isComposing || keymap.capture || !appState.user) return;
    const key = normKey(e);
    const action = KEY_ACTIONS.find((a) => keyOf(a[0]) === key);
    if (!action) return;
    // A letter, digit or sign may need Shift; the named keys (arrows, Space...) are used plain.
    if (e.shiftKey && (key.length > 1 || key === ' ')) return;
    const t = e.target.closest ? e.target : null;
    // Typing, dropdowns, menus, dialogs and tabs keep their keys.
    if (t?.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="dialog"], [role="menu"], [role="listbox"]')) return;
    if (document.body.classList.contains('np-open')) return;
    if (key.startsWith('Arrow') && t?.closest('[role="tab"]')) return;
    if (document.getElementById('embed-drawer').contains(t)) return;
    if (appState.route === 'settings' && SCROLL_KEYS.includes(key)) return;
    // A button or link reached with the keyboard keeps Space and Enter; one that was only clicked doesn't.
    const control = t?.closest('button, a');
    if ((key === ' ' || key === 'Enter') && control) {
      if (control.matches(':focus-visible')) return;
      control.blur();
    }
    e.preventDefault();
    if (e.repeat && !action[0].startsWith('vol_')) return; // holding a key down only repeats the volume
    action[3]();
  }

  async function loadKeymap() {
    const { data } = await api('api/auth.php?action=keymap');
    keymap.custom = {};
    if (data.ok) {
      KEY_ACTIONS.forEach(([name]) => {
        if (typeof data.keymap?.[name] === 'string') keymap.custom[name] = data.keymap[name];
      });
    }
    renderKeymap();
  }

  function renderKeymap() {
    document.getElementById('keymap-list').innerHTML = KEY_ACTIONS.map(([name, label]) => {
      const on = keymap.capture === name;
      const key = keyOf(name);
      return `<div class="keymap-row"><span>${label}</span><button type="button" class="key-cap${on ? ' is-capturing' : ''}${key ? '' : ' is-none'}" data-key-action="${name}" aria-label="${label}: ${on ? 'press a key' : escapeHtml(keyLabel(key))}">${on ? 'Press a key' : escapeHtml(keyLabel(key))}</button></div>`;
    }).join('');
    document.getElementById('keymap-reset').disabled = !Object.keys(keymap.custom).length;
  }

  async function saveKeymap(note) {
    const { data } = await api('api/auth.php?action=keymap', { method: 'POST', body: { keymap: keymap.custom } });
    document.getElementById('keymap-note').textContent = data.ok ? note : (data.error || 'Could not save the shortcuts.');
  }

  function assignKey(name, key) {
    const label = (n) => KEY_ACTIONS.find((a) => a[0] === n)[1];
    const set = (n, k) => {
      if (k === KEY_ACTIONS.find((a) => a[0] === n)[2]) delete keymap.custom[n];
      else keymap.custom[n] = k;
    };
    const other = key ? KEY_ACTIONS.find((a) => a[0] !== name && keyOf(a[0]) === key) : null;
    if (other) set(other[0], '');
    set(name, key);
    saveKeymap(!key ? `Saved. ${label(name)} has no shortcut.`
      : `Saved. ${label(name)}: ${keyLabel(key)}.${other ? ` ${label(other[0])} used that key and now has none.` : ''}`);
  }

  function initKeymap() {
    document.addEventListener('keydown', onShortcut);
    const list = document.getElementById('keymap-list');
    const stop = (name) => {
      keymap.capture = null;
      renderKeymap();
      if (name) list.querySelector(`[data-key-action="${name}"]`).focus();
    };
    list.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-key-action]');
      if (!btn) return;
      const name = btn.dataset.keyAction;
      keymap.capture = keymap.capture === name ? null : name;
      renderKeymap();
      list.querySelector(`[data-key-action="${name}"]`).focus();
    });
    document.addEventListener('keydown', (e) => {
      const name = keymap.capture;
      if (!name || ['Shift', 'Control', 'Alt', 'Meta', 'CapsLock', 'Dead', 'AltGraph'].includes(e.key)) return;
      if (e.key === 'Tab') { stop(); return; }
      if (e.ctrlKey || e.metaKey) return; // the browser's own shortcuts
      e.preventDefault();
      e.stopPropagation();
      if (e.key === 'Backspace' || e.key === 'Delete') assignKey(name, '');
      else if (e.key !== 'Escape') assignKey(name, normKey(e));
      stop(name);
    }, true);
    document.addEventListener('pointerdown', (e) => {
      if (keymap.capture && !e.target.closest('[data-key-action]')) stop();
    });
    document.getElementById('keymap-reset').addEventListener('click', () => {
      keymap.custom = {};
      renderKeymap();
      saveKeymap('Saved. All shortcuts are back to the defaults.');
    });
    renderKeymap();
  }

  // --- Row menu (•••): YouTube, Bandcamp, favourite, ban artist ---
  const rowMoreButton = () => `<button type="button" class="btn btn-ghost btn-icon-sm row-more" aria-haspopup="menu" aria-expanded="false" title="More" aria-label="More options">${ICONS.more}</button>`;

  /** Find the track behind a row in the playlist or the favourites. */
  function trackForRow(row) {
    if (row.dataset.favId) {
      const f = appState.favs.items.find((x) => x.id === Number(row.dataset.favId));
      return f ? favTrack(f) : null;
    }
    const own = row.closest('#shuf-list') ? shuf.items : (appState.playlist?.tracks || []);
    return own.find((t) => Number(t.id) === Number(row.dataset.trackId)) || null;
  }

  function initRowMenu() {
    const menu = document.getElementById('row-menu');
    if (!menu) return;
    let anchor = null;
    let track = null;

    const close = () => {
      menu.classList.add('hidden');
      if (anchor) anchor.setAttribute('aria-expanded', 'false');
      anchor = null;
      track = null;
    };

    const open = (btn) => {
      const row = btn.closest('.track-row');
      track = row ? trackForRow(row) : null;
      if (!track) return;
      anchor = btn;
      const artist = encodeURIComponent(track.artist_name || '');
      menu.querySelector('[data-menu="youtube"]').href = `https://www.youtube.com/results?search_query=${artist}&sp=EgIQAg%253D%253D`;
      menu.querySelector('[data-menu="bandcamp"]').href = `https://bandcamp.com/search?q=${artist}&item_type=b`;
      const fav = isFavourite(track);
      const favItem = menu.querySelector('[data-menu="fav"]');
      favItem.textContent = fav ? 'Remove favourite' : 'Add favourite';
      // A playlist track can be added; a song in the favourites can only be removed.
      favItem.classList.toggle('hidden', !fav && !(Number(track.id) > 0));
      menu.querySelector('[data-menu="ban"]').textContent = `Ban ${track.artist_name || 'artist'}`;
      menu.classList.remove('hidden');
      btn.setAttribute('aria-expanded', 'true');
      placePopover(menu, btn, true);
      menu.querySelector('[data-menu]').focus();
    };

    document.addEventListener('click', (e) => {
      const btn = e.target.closest('.row-more');
      if (!btn) return;
      e.stopPropagation();
      if (anchor === btn) close();
      else { close(); open(btn); }
    });

    menu.querySelectorAll('a[data-menu]').forEach((a) => a.addEventListener('click', () => setTimeout(close, 0)));
    menu.querySelector('[data-menu="fav"]').addEventListener('click', () => {
      const t = track;
      close();
      toggleFavourite(t);
    });
    menu.querySelector('[data-menu="ban"]').addEventListener('click', () => {
      const t = track;
      close();
      if (t) banTrack(t, 'artist');
    });

    menu.addEventListener('keydown', (e) => {
      const items = [...menu.querySelectorAll('[data-menu]:not(.hidden)')];
      const i = items.indexOf(document.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); (items[i + 1] || items[0]).focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); (items[i - 1] || items[items.length - 1]).focus(); }
      else if (e.key === 'Tab') close();
    });
    document.addEventListener('pointerdown', (e) => {
      if (!anchor || menu.contains(e.target) || anchor.contains(e.target)) return;
      close();
    }, true);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && anchor) {
        const a = anchor;
        close();
        a.focus();
        e.stopPropagation();
      }
    }, true);
    window.addEventListener('resize', close);
    window.addEventListener('scroll', close, { passive: true });
  }

  // --- Lidarr: add the playing artist for monitoring (admins only) ---
  const lidarrState = { configured: false, artists: new Set(), busy: false };

  async function loadLidarrState() {
    lidarrState.configured = false;
    lidarrState.artists = new Set();
    if (appState.user?.role === 'admin') {
      const { data } = await api('api/lidarr.php?action=status');
      lidarrState.configured = !!data.configured;
      if (lidarrState.configured) {
        const lib = await api('api/lidarr.php?action=library');
        if (lib.data.ok) lidarrState.artists = new Set(lib.data.artists || []);
      }
    }
    updateLidarrButtons();
  }

  // Same folding as the server's App::normalizeText: lower case, punctuation to spaces.
  const normName = (s) => String(s || '').trim().toLowerCase()
    .replace(/[^\p{L}\p{N}\s]+/gu, ' ').replace(/\s+/gu, ' ').trim();

  function updateLidarrButtons() {
    const artist = window.MuscaPlayer.getCurrentTrack()?.artist_name || '';
    ['p-lidarr', 'np-lidarr'].forEach((id) => paintLidarrButton(document.getElementById(id), artist));
    updateShufCard();
  }

  function paintLidarrButton(btn, artist) {
    if (!btn) return;
    const added = !!artist && lidarrState.artists.has(normName(artist));
    btn.classList.toggle('hidden', !lidarrState.configured);
    btn.classList.toggle('is-added', added);
    btn.classList.toggle('is-busy', lidarrState.busy);
    btn.disabled = !artist || added || lidarrState.busy;
    const label = added ? `${artist} is in Lidarr` : (artist ? `Add ${artist} to Lidarr` : 'Add artist to Lidarr');
    btn.setAttribute('aria-label', label);
    if (btn.id !== 'np-lidarr') btn.title = label;
  }

  async function addArtistToLidarr(artist) {
    if (!artist || lidarrState.busy) return;
    lidarrState.busy = true;
    updateLidarrButtons();
    playerNotice(`Adding ${artist} to Lidarr...`, { sticky: true });
    const { data } = await api('api/lidarr.php?action=add', { method: 'POST', body: { artist } });
    lidarrState.busy = false;
    if (data.ok) {
      lidarrState.artists.add(normName(artist));
      if (data.artist) lidarrState.artists.add(normName(data.artist));
      playerNotice(data.already
        ? `${data.artist || artist} is already in Lidarr.`
        : `Added ${data.artist || artist} to Lidarr, monitored.`);
    } else {
      playerNotice(data.error || 'Could not add this artist to Lidarr.');
    }
    updateLidarrButtons();
  }

  function initLidarrButtons() {
    ['p-lidarr', 'np-lidarr'].forEach((id) => {
      document.getElementById(id)?.addEventListener('click', (e) => {
        e.stopPropagation();
        addArtistToLidarr(window.MuscaPlayer.getCurrentTrack()?.artist_name);
      });
    });
  }

  // Tracks still waiting for the playback test are not part of the playlist yet.
  const visibleTracks = (pl) => (pl?.tracks || []).filter((t) => t.play_state !== 'pending');
  const isUnplayable = (t) => t.play_state === 'unplayable' || t.play_state === 'blocked';

  function markRowUnplayable(row) {
    row.classList.add('is-unplayable');
    row.classList.remove('is-playing');
    row.setAttribute('aria-disabled', 'true');
    row.removeAttribute('tabindex');
    row.title = 'Unplayable: skipped';
  }

  function renderPlaylistTracks(tracks) {
    const list = document.getElementById('pl-list');
    const playingId = currentTrackId();

    list.innerHTML = tracks.map((t, idx) => {
      const num = String(idx + 1).padStart(2, '0');
      const dead = isUnplayable(t);
      const activeCls = (playingId > 0 && Number(t.id) === playingId && !dead ? ' is-playing' : '') + (dead ? ' is-unplayable' : '');
      const deadLabel = t.play_state === 'blocked' ? 'Blacklisted: skipped' : 'Unplayable: skipped';
      const rowAttrs = dead
        ? `aria-disabled="true" title="${deadLabel}"`
        : `tabindex="0" aria-label="Play ${escapeHtml(t.title)} by ${escapeHtml(t.artist_name)}"`;
      return `
        <div class="track-row${activeCls}" data-track-idx="${idx}" data-track-id="${t.id}" role="listitem" ${rowAttrs}>
          <div class="track-idx"><span class="track-num">${num}</span><button type="button" class="row-toggle" tabindex="-1"></button></div>
          <div class="track-main">
            <div class="track-title">${escapeHtml(t.title)}</div>
            <div class="track-artist">${trackSubline(t)}</div>
          </div>
          <div class="track-reason">${escapeHtml(t.recommendation_reason || '')}</div>
          <div class="track-dur">${formatDuration(Number(t.duration_sec))}</div>
          <div class="track-actions">${rowMoreButton()}</div>
        </div>
      `;
    }).join('');

    bindTrackRows(list, (idx) => playShown(idx));
    renderPlaylistRuntime();
  }

  /** Clicks and keys on track rows (playlist and favourites): the row plays, its number toggles. */
  function bindTrackRows(list, playIdx) {
    // The playing row's number turns into a play / pause toggle.
    list.querySelectorAll('.row-toggle').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        window.MuscaPlayer.togglePlay();
      });
    });
    updateRowToggles();

    // The whole row plays the track; the ••• menu keeps its own click.
    list.querySelectorAll('.track-row').forEach((row) => {
      const play = () => {
        if (row.classList.contains('is-unplayable')) return;
        playIdx(Number(row.dataset.trackIdx));
      };
      row.addEventListener('click', (e) => {
        if (e.target.closest('a, button')) return;
        play();
      });
      row.addEventListener('keydown', (e) => {
        if (e.target !== row) return;
        // Space on the playing row falls through to the global play/pause shortcut.
        const isCurrent = Number(row.dataset.trackId) === currentTrackId();
        if (e.key === 'Enter' || (e.key === ' ' && !isCurrent)) {
          e.preventDefault();
          e.stopPropagation();
          play();
        }
      });
    });
  }

  function updateTrackRow(updated) {
    if (!appState.playlist?.tracks) return;
    const idx = appState.playlist.tracks.findIndex((t) => Number(t.id) === Number(updated.id));
    if (idx >= 0) {
      appState.playlist.tracks[idx] = updated;
      renderPlaylistTracks(appState.playlist.tracks);
    }
  }

  function highlightPlayingRow() {
    const id = currentTrackId();
    document.querySelectorAll('#pl-list .track-row').forEach((row) => {
      row.classList.toggle('is-playing', id > 0 && Number(row.dataset.trackId) === id && !row.classList.contains('is-unplayable'));
    });
    // Favourites: the playing song is marked wherever it is playing from (playlist or favourites).
    const cur = window.MuscaPlayer.getCurrentTrack();
    const key = cur ? favKey(cur.artist_name, cur.title) : '';
    document.querySelectorAll('#fav-list .track-row').forEach((row) => {
      row.classList.toggle('is-playing', !!key && row.dataset.key === key && !row.classList.contains('is-unplayable'));
    });
    updateRowToggles();
  }

  /** The playing row shows a play / pause button in place of its number. */
  function updateRowToggles() {
    const playing = window.MuscaPlayer.isPlaying();
    document.querySelectorAll('#pl-list .row-toggle, #fav-list .row-toggle').forEach((btn) => {
      const want = playing ? 'pause' : 'play';
      if (btn.dataset.icon === want) return;
      btn.dataset.icon = want;
      btn.innerHTML = ICONS[want];
      const label = playing ? 'Pause' : 'Play';
      btn.setAttribute('aria-label', label);
      btn.title = label;
    });
  }

  /**
   * The player keeps the queue of the playlist it is playing. Looking at another playlist doesn't
   * touch it; the queue only moves to the shown playlist when one of its tracks is played.
   */
  const shownIsQueued = () => appState.playlist && Number(appState.queuePlaylistId) === Number(appState.playlist.id);
  const currentTrackId = () => Number(window.MuscaPlayer.getCurrentTrack()?.id || 0);

  function playShown(idx) {
    const pl = appState.playlist;
    if (!pl) return;
    if (!shownIsQueued()) {
      window.MuscaPlayer.setQueue(visibleTracks(pl));
      appState.queuePlaylistId = Number(pl.id);
    }
    window.MuscaPlayer.playAt(idx);
  }

  /** Artist, album and year under the title; phones hide the album (CSS) to stay on one line. */
  function trackSubline(t) {
    const album = t.album_name ? `<span class="track-album"> · ${escapeHtml(t.album_name)}</span>` : '';
    const year = Number(t.release_year) > 0 ? ` · ${Number(t.release_year)}` : '';
    return `${escapeHtml(t.artist_name)}${album}${year}`;
  }

  /**
   * Album names, years and lengths are looked up in the background after a playlist is shown,
   * a few seconds per request, and patched into the rows as they arrive.
   */
  let metaFilling = false;
  async function fillMissingMeta() {
    if (metaFilling) return;
    metaFilling = true;
    try {
      for (let i = 0; i < 25; i++) {
        const pl = appState.playlist;
        if (!pl || !(pl.tracks || []).some((t) => Number(t.album_checked) !== 1)) break;
        const { data } = await api('api/playlist.php?action=fill_meta', { method: 'POST', body: { id: pl.id } });
        if (!data.ok) break;
        const shown = appState.playlist;
        if (shown && Number(shown.id) === Number(data.id)) {
          const byId = new Map((data.tracks || []).map((r) => [Number(r.id), r]));
          (shown.tracks || []).forEach((t) => {
            const r = byId.get(Number(t.id));
            if (!r) return;
            Object.assign(t, { album_name: r.album_name, release_year: r.release_year, duration_sec: r.duration_sec, album_checked: r.album_checked });
            const row = document.querySelector(`#pl-list .track-row[data-track-id="${Number(t.id)}"]`);
            if (!row) return;
            row.querySelector('.track-artist').innerHTML = trackSubline(t);
            row.querySelector('.track-dur').textContent = formatDuration(Number(t.duration_sec));
          });
          renderPlaylistRuntime();
        }
        if (!data.remaining && shown && Number(shown.id) === Number(data.id)) break;
      }
    } finally {
      metaFilling = false;
    }
  }

  function showPlaylist(pl, playlists) {
    appState.playlist = pl;
    const tracks = visibleTracks(pl);
    // Refresh the queue if this is the playlist being played, or if nothing has been played yet.
    if (shownIsQueued() || !window.MuscaPlayer.getCurrentTrack()) {
      window.MuscaPlayer.setQueue(tracks);
      appState.queuePlaylistId = Number(pl.id);
    }
    if (playlists) renderPlaylistSelect(playlists, pl.id);
    document.getElementById('pl-empty').classList.add('hidden');
    renderPlaylistHeader(pl);
    renderPlaylistTracks(tracks);
    fillMissingMeta();
  }

  /**
   * New tracks are added "pending" and only join the playlist once they really played in this
   * browser (hidden, muted). Tracks the player refuses are dropped and never suggested again, and
   * the server is asked for more in steps of about a minute until the playlist is full.
   */
  async function verifyAndFill(playlist) {
    const target = Number(playlist.target_count) || visibleTracks(playlist).length;
    const tried = new Set();
    let current = playlist;
    let skipped = 0;
    let emptySteps = 0;
    const playableCount = () => visibleTracks(current).filter((t) => !isUnplayable(t)).length;

    for (let round = 0; round < 12; round++) {
      const pending = (current.tracks || []).filter((t) => t.play_state === 'pending' && !tried.has(Number(t.id)));
      if (pending.length) {
        pending.forEach((t) => tried.add(Number(t.id)));
        const okIds = [];
        const results = await window.MuscaPlayer.probeTracks(pending, (done, total) => {
          const extra = skipped ? ` · ${skipped} unplayable skipped` : '';
          showNotice('pl-note', `Testing playback: ${done}/${total} · ${playableCount()}/${target} ready${extra}`);
        }, 3, (r) => {
          // Show each track as soon as it has played.
          if (!r.ok || r.reason === 'timeout') return;
          okIds.push(Number(r.track.id));
          r.track.play_state = 'ok';
          if (r.switchedTo) {
            r.track.source_id = r.switchedTo.id;
            r.track.source_type = r.switchedTo.t === 'ytmusic' ? 'ytmusic' : 'youtube';
          }
          showPlaylist(current);
        });

        await Promise.all(results.filter((r) => r.ok && r.switchedTo).map((r) => api('api/playlist.php?action=set_source', {
          method: 'POST',
          body: { id: r.track.id, source_id: r.switchedTo.id },
        })));

        const failed = results.filter((r) => !r.ok)
          .map((r) => ({ id: r.track.id, reason: r.reason, blocklist: true }));
        const unsure = results.filter((r) => r.ok && r.reason === 'timeout');
        // No answer from YouTube at all: the test itself can't run here (e.g. tab in the background).
        const stuck = unsure.length > 0 && okIds.length === 0;
        if (!stuck) {
          unsure.forEach((r) => failed.push({ id: r.track.id, reason: 'No answer from the player', blocklist: false }));
        }
        skipped += failed.length;

        const { data } = await api('api/playlist.php?action=verify_results', {
          method: 'POST',
          body: { id: current.id, ok: okIds, failed },
        });
        if (!data.ok || !data.playlist) break;
        current = data.playlist;
        showPlaylist(current);
        if (stuck) {
          showNotice('pl-note', 'The playback test got no answer from YouTube. Keep this tab open and in front, then reload to continue.');
          return;
        }
      }

      const have = playableCount();
      if (have >= target) break;

      const extra = skipped ? `${skipped} unplayable skipped · ` : '';
      showNotice('pl-note', `${extra}finding more tracks (${have}/${target})...`);
      const { data } = await api('api/playlist.php?action=top_up', { method: 'POST', body: { id: current.id } });
      if (!data.ok || !data.playlist) break;
      current = data.playlist;
      showPlaylist(current);
      const got = Number(data.added) || 0;
      // Nothing found and the step didn't run out of time: the engines have no more to give.
      if (!got) {
        emptySteps++;
        if (!data.out_of_time || emptySteps >= 2) break;
      } else {
        emptySteps = 0;
      }
    }

    // Final state straight from the server.
    const { data } = await api(`api/playlist.php?action=today&id=${encodeURIComponent(current.id)}`);
    if (data.ok && data.playlist) {
      showPlaylist(data.playlist, data.playlists);
      const count = visibleTracks(data.playlist).filter((t) => !isUnplayable(t)).length;
      const parts = [`${count} of ${target} tracks verified playable`];
      if (skipped) parts.push(`${skipped} unplayable skipped`);
      showNotice('pl-note', parts.join(' · '));
      appState.isGenerating = false; // generation is over: let the finished playlist go to YouTube
      maybeAutoSend(appState.playlist);
    }
  }

  /** Runs a generate / verify job with the Generate button locked. */
  async function runGeneration(job) {
    if (appState.isGenerating) return;
    appState.isGenerating = true;
    const btn = document.getElementById('pl-regenerate');
    btn.disabled = true;
    btn.textContent = 'Testing...';
    try {
      await job(btn);
    } finally {
      appState.isGenerating = false;
      btn.disabled = false;
      btn.textContent = 'Generate';
      if (appState.playlist) renderYouTubeButtons(appState.playlist);
    }
  }

  async function generateRecommendations(isAuto = false) {
    if (appState.isGenerating) return;
    appState.isGenerating = true;
    const btn = document.getElementById('pl-regenerate');
    btn.disabled = true;
    btn.textContent = 'Generating...';
    showNotice(
      'pl-note',
      isAuto
        ? 'Generating daily recommendations and checking playback sources... this can take a minute.'
        : 'Generating new recommendations and checking playback sources... this can take a minute.'
    );

    try {
      const { data } = await api('api/playlist.php?action=generate', { method: 'POST', body: {} });
      if (!data.ok) {
        showNotice('pl-note', data.error || 'Could not generate recommendations.');
        return;
      }

      renderLastGeneratedLabel(data.playlist.created_at || data.last_generated_at || null);
      showPlaylist(data.playlist, data.playlists);
      btn.textContent = 'Testing...';
      await verifyAndFill(data.playlist);
    } finally {
      appState.isGenerating = false;
      btn.disabled = false;
      btn.textContent = 'Generate';
      if (appState.playlist) renderYouTubeButtons(appState.playlist);
    }
  }

  // --- Library View ---
  async function triggerLibrarySync(noticeId) {
    showNotice(noticeId, 'Syncing Jellyfin audio library...');
    const btn = document.getElementById('lib-sync-btn');
    if (btn) btn.disabled = true;
    const { data } = await api('api/library.php?action=sync', { method: 'POST', body: {} });
    if (btn) btn.disabled = false;
    if (!data.ok) {
      showNotice(noticeId, data.error || 'Sync failed.');
      return false;
    }
    showNotice(noticeId, `Indexed ${data.tracks} tracks across ${data.artists} artists.`);
    return true;
  }

  async function loadLibrary() {
    const qs = new URLSearchParams({
      action: 'summary',
      tab: appState.libTab,
      sort: appState.libSort,
      page: String(appState.libPage),
      q: appState.libQuery,
    });
    const { data } = await api(`api/library.php?${qs.toString()}`);
    if (!data.ok) return;

    const s = data.stats;
    document.getElementById('lib-stats').textContent =
      `Artists: ${s.artists} · Tracks: ${s.tracks} · Last sync: ${formatDate(s.last_sync_at)} · Next weekly: ${s.next_sync_at ? formatDate(s.next_sync_at) : 'Pending'}`;

    // Sort by Last.fm plays is offered once a Last.fm profile is loaded (artists only).
    const sortSel = document.getElementById('lib-sort');
    sortSel.classList.toggle('hidden', !(s.lastfm_artists > 0 && data.tab === 'artists'));
    sortSel.value = data.sort || 'tracks';
    const byPlays = data.sort === 'plays';

    const list = document.getElementById('lib-list');
    if (!data.items.length) {
      list.innerHTML = `<div class="empty-state"><p class="muted">No indexed items match.</p></div>`;
    } else if (data.tab === 'artists') {
      list.innerHTML = data.items.map((a) => {
        const genres = (JSON.parse(a.genres_json || '[]') || []).slice(0, 3).join(', ');
        return `
          <div class="lib-row lib-artist-row">
            <div class="track-title">${escapeHtml(a.name)}</div>
            <div class="track-artist lib-genres">${escapeHtml(genres || '—')}</div>
            <div class="track-dur">${byPlays
              ? `${Number(a.playcount).toLocaleString()} plays`
              : `${Number(a.track_count)} tracks`}</div>
          </div>
        `;
      }).join('');
    } else {
      list.innerHTML = data.items.map((t) => `
        <div class="lib-row lib-track-row">
          <div class="track-main">
            <div class="track-title">${escapeHtml(t.title)}</div>
            <div class="track-artist">${escapeHtml(t.artist_name)}<span class="lib-album-inline">${t.album_name ? ` / ${escapeHtml(t.album_name)}` : ''}</span></div>
          </div>
          <div class="track-artist lib-album">${escapeHtml(t.album_name || '—')}</div>
          <div class="track-dur">${formatDuration(Number(t.duration_sec))}</div>
        </div>
      `).join('');
    }

    const totalPages = Math.max(1, Math.ceil((data.filtered_total || 0) / (data.per_page || 50)));
    const pag = document.getElementById('lib-pagination');
    pag.classList.toggle('hidden', totalPages <= 1);
    document.getElementById('lib-page-info').textContent = `Page ${data.page} of ${totalPages}`;
    document.getElementById('lib-prev').disabled = data.page <= 1;
    document.getElementById('lib-next').disabled = data.page >= totalPages;
  }

  // --- Diagnostics ---
  const DIAG_ICON = { ok: '✓', warn: '!', fail: '✕', info: 'i', skip: '–' };

  function renderDiagGroup(el, title, checks) {
    const counts = { ok: 0, warn: 0, fail: 0 };
    checks.forEach((c) => { if (counts[c.status] !== undefined) counts[c.status]++; });
    const worst = counts.fail ? 'fail' : counts.warn ? 'warn' : 'ok';
    const tally = [counts.fail && `${counts.fail} failed`, counts.warn && `${counts.warn} ${counts.warn === 1 ? 'warning' : 'warnings'}`, `${counts.ok} ok`].filter(Boolean).join(' · ');
    el.className = `diag-group is-${worst}`;
    el.innerHTML = `
      <div class="diag-group-head"><h3>${escapeHtml(title)}</h3><span class="mono-sm">${tally}</span></div>
      ${checks.map((c) => `
        <div class="diag-row is-${c.status}">
          <span class="diag-icon" aria-label="${c.status}">${DIAG_ICON[c.status] || ''}</span>
          <div class="diag-label">${escapeHtml(c.label)}</div>
          <div class="diag-body">
            ${c.detail ? `<div class="diag-detail">${escapeHtml(c.detail)}</div>` : ''}
            ${c.fix && (c.status === 'fail' || c.status === 'warn') ? `<div class="diag-fix">${escapeHtml(c.fix)}</div>` : ''}
          </div>
        </div>`).join('')}`;
    return counts;
  }

  /** Checks that only the browser can do: public file exposure and embedded playback on this site. */
  async function browserDiagnostics(meta) {
    const out = [];
    const head = async (path) => {
      try {
        const r = await fetch(path, { method: 'GET', cache: 'no-store', credentials: 'omit' });
        const body = r.ok ? await r.text() : '';
        return { status: r.status, body };
      } catch (_) {
        return { status: 0, body: '' };
      }
    };

    const folder = meta.data_folder || 'data';
    const nginxRule = `location ~ ^/musca/(app|config|data[^/]*)/ { deny all; return 403; }`;
    for (const [file, what] of [['musca.sqlite', 'database (users, settings)'], ['.app_key', 'encryption key']]) {
      const r = await head(`${folder}/${file}?diag=${Date.now()}`);
      if (r.status === 200 && r.body.length > 0) {
        out.push({ status: 'fail', label: `Private file: ${file}`, detail: `The ${what} can be downloaded by anyone who knows its address.`,
          fix: `Block the folder in the web server. For nginx, add inside the server block, then reload nginx: ${nginxRule}. Afterwards change the keys and passwords stored in the app.` });
      } else {
        out.push({ status: 'ok', label: `Private file: ${file}`, detail: `Not downloadable (HTTP ${r.status || 'blocked'}).` });
      }
    }
    const cfg = await head(`config/config.php?diag=${Date.now()}`);
    (cfg.status === 200 && cfg.body.includes('<?php'))
      ? out.push({ status: 'fail', label: 'PHP source', detail: 'config/config.php is served as text instead of being run.', fix: 'PHP is not handling .php files for this folder; check the web server PHP configuration.' })
      : out.push({ status: 'ok', label: 'PHP source', detail: 'Configuration files are not readable.' });

    // Real embedded playback test of a known public video, in hidden muted players
    try {
      const probe = window.MuscaPlayer.probeTracks([{ source_type: 'youtube', source_id: meta.test_video, title: 'test', artist_name: 'test' }]);
      const timeout = new Promise((res) => setTimeout(() => res(null), 25000));
      const res = await Promise.race([probe, timeout]);
      const r = res && res[0];
      if (!r) {
        out.push({ status: 'fail', label: 'YouTube player', detail: 'The YouTube player did not load within 25 s.',
          fix: 'A content blocker or network filter may be blocking youtube.com in this browser. Allow youtube.com and www.youtube-nocookie.com.' });
      } else if (r.refused) {
        out.push({ status: 'fail', label: 'YouTube player', detail: 'YouTube refused to play here (error 153): it was not told which site embeds the player.',
          fix: 'Check that no browser extension or proxy removes the referrer, and that the web server does not send "Referrer-Policy: no-referrer".' });
      } else if (r.ok && r.reason === 'timeout') {
        out.push({ status: 'warn', label: 'YouTube player', detail: 'The test video loaded but did not start within 15 s.',
          fix: 'Usually a slow connection; run the checks again. If it keeps happening, check the browser allows autoplay of muted video.' });
      } else if (r.ok) {
        out.push({ status: 'ok', label: 'YouTube player', detail: `Embedded playback works on ${location.hostname}.` });
      } else {
        out.push({ status: 'fail', label: 'YouTube player', detail: `A known public video would not play: ${r.reason || 'unknown error'}.`,
          fix: /150|101|153/.test(String(r.reason)) ? 'YouTube refuses embedded playback on this address. It usually works on the real domain but not on localhost or IP addresses.' : 'Reload the page and try again; check the browser console for errors.' });
      }
    } catch (e) {
      out.push({ status: 'fail', label: 'YouTube player', detail: `Test crashed: ${e.message}` });
    }
    return out;
  }

  async function runDiagnostics() {
    appState.diagRan = true;
    const btn = document.getElementById('diag-run');
    const box = document.getElementById('diag-results');
    const summary = document.getElementById('diag-summary');
    btn.disabled = true;
    btn.textContent = 'Running...';
    summary.textContent = 'Running checks...';

    const { data: meta } = await api('api/diagnostics.php?group=meta');
    if (!meta.ok) {
      summary.textContent = meta.error || 'Could not start the checks.';
      btn.disabled = false;
      btn.textContent = 'Run checks';
      return;
    }
    const groups = [...Object.entries(meta.groups), ['browser', 'This browser']];
    box.innerHTML = groups.map(([key, title]) => `
      <section class="diag-group is-pending" id="diag-${key}">
        <div class="diag-group-head"><h3>${escapeHtml(title)}</h3><span class="mono-sm">Checking...</span></div>
      </section>`).join('');

    const totals = { ok: 0, warn: 0, fail: 0 };
    const add = (c) => { totals.ok += c.ok; totals.warn += c.warn; totals.fail += c.fail; };
    await Promise.all(groups.map(async ([key, title]) => {
      const el = document.getElementById(`diag-${key}`);
      let checks;
      if (key === 'browser') {
        checks = await browserDiagnostics(meta);
      } else {
        const { data } = await api(`api/diagnostics.php?group=${key}`);
        checks = data.ok ? data.checks : [{ status: 'fail', label: 'Checks', detail: data.error || 'The server did not answer.', fix: 'Reload the page and run the checks again.' }];
      }
      add(renderDiagGroup(el, title, checks));
    }));

    const when = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    summary.textContent = `${totals.fail} failed · ${totals.warn} ${totals.warn === 1 ? 'warning' : 'warnings'} · ${totals.ok} ok · checked at ${when}`;
    summary.className = `help-text mono-sm diag-summary is-${totals.fail ? 'fail' : totals.warn ? 'warn' : 'ok'}`;
    btn.disabled = false;
    btn.textContent = 'Run again';
  }

  async function loadSyncLogs() {
    const el = document.getElementById('settings-logs');
    const { data } = await api('api/library.php?action=logs');
    if (!data.ok) {
      el.innerHTML = `<div class="muted">${escapeHtml(data.error || 'Could not load the sync log.')}</div>`;
      return;
    }
    const errs = data.errors || [];
    document.getElementById('service-errors').innerHTML = errs.map((e) => `
      <div class="log-row log-error-row">
        <span>${escapeHtml(formatDate(e.last_at))}${Number(e.hits) > 1 ? ` · ×${Number(e.hits)}` : ''}</span>
        <span><strong class="log-service">${escapeHtml(e.service)}</strong> ${escapeHtml(e.message)}</span>
      </div>
    `).join('') || '<div class="muted">No service errors recorded.</div>';
    el.innerHTML = (data.logs || []).map((l) => `
      <div class="log-row">
        <span>${escapeHtml(formatDate(l.started_at))} · ${escapeHtml(String(l.status || '').toUpperCase())}</span>
        <span>${escapeHtml(l.message || '')}</span>
      </div>
    `).join('') || '<div class="muted">No sync runs recorded yet.</div>';
  }

  async function clearLogs(scope) {
    if (scope === 'all' && !window.confirm('Clear all service errors and the sync log?')) return;
    const { data } = await api('api/library.php?action=logs_clear', { method: 'POST', body: { scope } });
    showNotice('settings-notice', data.ok
      ? `Removed ${Number(data.removed) || 0} log entr${Number(data.removed) === 1 ? 'y' : 'ies'}.`
      : (data.error || 'Could not clear the logs.'));
    loadSyncLogs();
  }

  function showHistoryTab(name) {
    appState.historyTab = name;
    document.querySelectorAll('[data-history-tab]').forEach((b) => {
      const on = b.dataset.historyTab === name;
      b.classList.toggle('active', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    document.querySelectorAll('[data-history-panel]').forEach((p) => {
      p.classList.toggle('hidden', p.dataset.historyPanel !== name);
    });
    if (name === 'blacklist') loadBlacklist();
    else if (name === 'favourites') { renderFavouritesHistory(); loadFavourites(); }
    else loadHistory();
  }

  function renderBlacklist(items) {
    const list = document.getElementById('blacklist-list');
    const meta = document.getElementById('blacklist-meta');
    appState.blacklistItems = items;
    setSeedBans(items);
    const count = (kind) => items.filter((i) => i.kind === kind).length;
    const tracks = count('track');
    const artists = count('artist');
    const seeds = count('seed');
    const clearAll = document.getElementById('blacklist-clear');
    if (clearAll) clearAll.classList.toggle('hidden', !items.length);
    const filterEl = document.getElementById('blacklist-filter');
    if (filterEl) filterEl.classList.toggle('hidden', !items.length);
    const filter = filterEl?.value || 'all';
    meta.textContent = items.length
      ? [`${tracks} disabled ${tracks === 1 ? 'track' : 'tracks'}`,
        `${artists} banned ${artists === 1 ? 'artist' : 'artists'}`,
        `${seeds} excluded ${seeds === 1 ? 'seed' : 'seeds'}`].join(' · ')
      : 'Disabled tracks and banned artists are never suggested again; excluded seeds are never used to find new ones.';
    if (!items.length) {
      list.innerHTML = '<div class="empty-state"><p class="muted">Nothing blacklisted. Use the ban button in the player to disable a track or ban an artist, or click a seed under a playlist to stop using it.</p></div>';
      return;
    }
    // Artist entries say why: banned from recommendations, or excluded as a seed.
    const kindLabel = { artist: 'Recommendation', seed: 'Seed', track: 'Track disabled' };
    const shown = filter === 'all' ? items : items.filter((i) => i.kind === filter);
    if (!shown.length) {
      list.innerHTML = '<div class="empty-state"><p class="muted">Nothing of this kind on the blacklist.</p></div>';
      return;
    }
    list.innerHTML = shown.map((i) => {
      const isTrack = i.kind === 'track';
      const d = new Date(i.created_at);
      const date = Number.isNaN(d.getTime()) ? '' : d.toISOString().slice(0, 10);
      const label = i.kind === 'seed' ? 'Use as seed again' : (isTrack ? 'Enable track again' : 'Remove artist ban');
      return `
        <div class="blacklist-row">
          <div class="track-main">
            <div class="track-title">${escapeHtml(isTrack ? (i.title || '') : i.artist_name)}</div>
            <div class="track-artist">${isTrack ? `${escapeHtml(i.artist_name)} · ` : ''}${kindLabel[i.kind] || escapeHtml(i.kind)}</div>
          </div>
          <div class="history-date mono-sm">${date}</div>
          <div class="track-actions">
            <button type="button" class="btn btn-ghost btn-sm" data-unban="${escapeHtml(i.item_key)}" title="${label}" aria-label="${label}">Unban</button>
          </div>
        </div>
      `;
    }).join('');
    list.querySelectorAll('[data-unban]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        btn.disabled = true;
        const { data } = await api('api/playlist.php?action=blacklist_remove', { method: 'POST', body: { key: btn.dataset.unban } });
        if (data.ok) {
          renderBlacklist(data.items || []);
          appState.blacklistChanged = true;
        } else {
          btn.disabled = false;
        }
      });
    });
  }

  async function clearBlacklist() {
    if (!window.confirm('Unban everything on the blacklist? Disabled tracks, banned artists and excluded seeds can all be suggested or used again.')) return;
    const { data } = await api('api/playlist.php?action=blacklist_clear', { method: 'POST' });
    if (data.ok) {
      renderBlacklist([]);
      appState.blacklistChanged = true;
    }
  }

  async function loadBlacklist() {
    const { data } = await api('api/playlist.php?action=blacklist_list');
    if (data.ok) renderBlacklist(data.items || []);
  }

  async function loadHistory() {
    const list = document.getElementById('history-list');
    const meta = document.getElementById('history-meta');
    const { data } = await api('api/library.php?action=history');
    if (!data.ok) return;

    const rows = data.history || [];
    meta.textContent = `${rows.length} generated ${rows.length === 1 ? 'playlist' : 'playlists'}`;

    if (!rows.length) {
      list.innerHTML = '<div class="empty-state"><p class="muted">No playlists generated yet.</p></div>';
      return;
    }

    list.innerHTML = rows.map((p) => {
      const idx = `#${String(p.history_index || 0).padStart(2, '0')}`;
      const d = new Date(p.created_at);
      const valid = !Number.isNaN(d.getTime());
      const pad = (n) => (n < 10 ? '0' + n : String(n));
      const datePart = valid ? `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}` : escapeHtml(p.playlist_date);
      const timePart = valid ? `${pad(d.getHours())}:${pad(d.getMinutes())}` : '';
      const rel = formatLastGenerated(p.created_at);
      return `
        <div class="history-row">
          <div class="track-idx">${idx}</div>
          <div class="track-main">
            <a href="#playlist" class="track-title history-link" data-history-open="${Number(p.id)}" title="Open in playlist">${escapeHtml(playlistTitle(p))}</a>
            <div class="track-artist">${escapeHtml(p.engine_used || '')} · ${rel}</div>
          </div>
          <div class="history-date mono-sm">${datePart}</div>
          <div class="history-time mono-sm">${timePart}</div>
          <div class="track-dur history-count">${Number(p.track_count)} tracks</div>
          <div class="track-actions">
            <button type="button" class="btn btn-ghost btn-icon-sm history-delete admin-only" data-history-delete="${Number(p.id)}" data-label="${escapeHtml(idx)}" title="Delete playlist" aria-label="Delete playlist ${escapeHtml(idx)}">${ICONS.trash}</button>
          </div>
        </div>
      `;
    }).join('');

    list.querySelectorAll('[data-history-open]').forEach((btn) => {
      btn.addEventListener('click', async (e) => {
        e.preventDefault();
        navigate('playlist', { skipLoad: true });
        await loadPlaylist(Number(btn.dataset.historyOpen));
      });
    });

    list.querySelectorAll('[data-history-delete]').forEach((btn) => {
      btn.addEventListener('click', () => deletePlaylist(Number(btn.dataset.historyDelete), btn.dataset.label, btn));
    });
  }

  async function deletePlaylist(id, label, btn) {
    if (!window.confirm(`Delete playlist ${label}? Its tracks are removed from Musca, and its copy on YouTube Music is deleted too. This can't be undone.`)) return;
    if (btn) btn.disabled = true;
    const { data } = await api('api/playlist.php?action=delete', { method: 'POST', body: { id } });
    if (!data.ok) {
      if (btn) btn.disabled = false;
      showNotice('settings-notice', data.error || 'Could not delete this playlist.');
      return;
    }
    // The playlist view loads the latest playlist next time if this one was showing.
    if (Number(appState.playlist?.id) === id) appState.playlist = null;
    const yt = data.youtube || {};
    showNotice('settings-notice', `Deleted playlist ${label}.`
      + (yt.deleted ? ' Its YouTube Music copy was deleted too.' : '')
      + (yt.error ? ` The YouTube Music copy was kept: ${String(yt.error).replace(/^YouTube:\s*/, '')}` : ''));
    loadHistory();
  }

  // --- Settings View ---
  const SETTINGS_FORM_TABS = ['jellyfin', 'youtube', 'lastfm', 'lidarr', 'discovery'];
  const SERVICE_TABS = ['jellyfin', 'youtube', 'lastfm', 'lidarr'];
  const SETTINGS_PUBLIC_TABS = ['history', 'library', 'keymap', 'account'];

  function showSettingsTab(name) {
    const isAdmin = appState.user?.role === 'admin';
    // "Services" opens its last used sub-tab (Jellyfin, Youtube or Last.fm).
    if (name === 'services') name = appState.servicesTab || 'jellyfin';
    if (!isAdmin && !SETTINGS_PUBLIC_TABS.includes(name)) name = 'history';
    const isService = SERVICE_TABS.includes(name);
    if (isService) appState.servicesTab = name;
    appState.settingsTab = name;
    showNotice('settings-notice', '');
    document.querySelectorAll('[data-settings-tab]').forEach((t) => {
      const key = t.dataset.settingsTab;
      const on = key === name || (key === 'services' && isService);
      t.classList.toggle('active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      if (on && t.closest('.settings-tabs')) t.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'smooth' });
    });
    document.querySelector('.services-subtabs').classList.toggle('hidden', !isService);
    document.querySelectorAll('[data-settings-panel]').forEach((p) => {
      p.classList.toggle('hidden', p.dataset.settingsPanel !== name);
    });
    // Save buttons only make sense on the tabs that hold settings fields.
    document.getElementById('view-settings').classList.toggle('settings-has-form', SETTINGS_FORM_TABS.includes(name));
    if (name === 'logs') loadSyncLogs();
    if (name === 'diagnostics' && !appState.diagRan) runDiagnostics();
    if (name === 'history') showHistoryTab(appState.historyTab || 'playlists');
    if (name === 'library') loadLibrary();
  }

  async function loadSettings() {
    showSettingsTab(appState.settingsTab);
    if (appState.user?.role !== 'admin') return; // non-admins only see the Account section
    const { data } = await api('api/settings.php?action=get');
    if (!data.ok) return;
    const s = data.settings;
    const sec = s.secrets || {};

    document.getElementById('s-jf-url').value = s.jellyfin_url || '';
    document.getElementById('s-jf-key').value = sec.jellyfin_api_key_set ? '••••••••' : '';
    document.getElementById('s-jf-user').value = s.jellyfin_user_id || '';
    document.getElementById('s-jf-lib').value = s.jellyfin_library_id || '';

    document.getElementById('s-yt-key').value = sec.youtube_api_key_set ? '••••••••' : '';
    document.getElementById('s-ytm-email').value = s.ytmusic_account_email || '';
    document.getElementById('s-ytm-bridge').value = s.ytmusic_bridge_url || '';
    document.getElementById('s-ytm-bridge-token').value = sec.ytmusic_bridge_token_set ? '••••••••' : '';
    document.getElementById('s-ytm-cookie').value = sec.ytmusic_cookie_set ? '••••••••' : '';

    document.getElementById('s-mode').value = s.discovery_mode || 'auto';
    document.getElementById('s-lastfm-key').value = sec.lastfm_api_key_set ? '••••••••' : '';
    document.getElementById('s-count').value = s.daily_track_count || '20';
    document.getElementById('s-exclude-known').value = s.exclude_known_artists || '1';

    document.getElementById('s-lastfm-user').value = s.lastfm_username || '';
    document.getElementById('s-lastfm-bias').value = String(Math.round(Number(s.lastfm_bias || 0) / 10) * 10);
    document.getElementById('s-lastfm-period').value = s.lastfm_period || 'overall';
    renderLastFmStatus(data.lastfm);

    document.getElementById('s-lidarr-url').value = s.lidarr_url || '';
    document.getElementById('s-lidarr-key').value = sec.lidarr_api_key_set ? '••••••••' : '';
    document.getElementById('s-lidarr-user').value = s.lidarr_username || '';
    document.getElementById('s-lidarr-pass').value = sec.lidarr_password_set ? '••••••••' : '';
    document.getElementById('s-lidarr-search').value = s.lidarr_search_on_add === '0' ? '0' : '1';
    appState.lidarrSaved = {
      root: s.lidarr_root_folder || '',
      quality: s.lidarr_quality_profile || '',
      meta: s.lidarr_metadata_profile || '',
    };
    fillLidarrOptions(null);
    const lidarrReady = !!s.lidarr_url && sec.lidarr_api_key_set;
    document.getElementById('lidarr-status').textContent = lidarrReady
      ? `Set up for ${s.lidarr_url}. Test the connection to choose a root folder and profiles.`
      : 'Not connected. Enter the server URL and API key, then save.';
    if (lidarrReady) testLidarr(false);

    document.getElementById('s-yt-client-id').value = s.youtube_oauth_client_id || '';
    document.getElementById('s-yt-client-secret').value = sec.youtube_oauth_client_secret_set ? '••••••••' : '';
    document.getElementById('s-yt-export').value = s.youtube_export_enabled === '1' ? '1' : '0';
    document.getElementById('s-yt-privacy').value = s.youtube_export_privacy === 'unlisted' ? 'unlisted' : 'private';
    renderYouTubeStatus(data.youtube);
    if (appState.pendingSettingsNotice) {
      showNotice('settings-notice', appState.pendingSettingsNotice);
      appState.pendingSettingsNotice = '';
    }

    loadUsers();
  }

  function renderLastFmStatus(st) {
    const el = document.getElementById('lastfm-status');
    const btn = document.getElementById('lastfm-sync-btn');
    if (!el) return;
    btn.disabled = !st?.username;
    if (!st?.username) {
      el.textContent = 'Not connected. Enter a username and save.';
    } else if (!st.has_key) {
      el.textContent = `${st.username}: add a Last.fm API key to read listening history.`;
    } else if (!st.count) {
      el.textContent = `${st.username}: no artists loaded yet. Press Refresh.`;
    } else {
      const range = { overall: 'all time', '12month': 'last year', '1month': 'last month' }[st.period] || 'all time';
      el.textContent = `${st.username}: ${st.count.toLocaleString()} artists (${range}) · updated ${formatDate(st.synced_at)}`;
    }
  }

  async function syncLastFm() {
    const btn = document.getElementById('lastfm-sync-btn');
    btn.disabled = true;
    showNotice('settings-notice', 'Loading Last.fm listening history...');
    const { data } = await api('api/settings.php?action=lastfm_sync', { method: 'POST', body: {} });
    btn.disabled = false;
    if (data.lastfm) renderLastFmStatus(data.lastfm);
    showNotice('settings-notice', data.ok
      ? `Loaded ${Number(data.count).toLocaleString()} artists from Last.fm.`
      : (data.error || 'Could not load Last.fm data.'));
  }

  async function saveSettings(e) {
    if (e) e.preventDefault();
    const payload = {
      jellyfin_url: document.getElementById('s-jf-url').value.trim(),
      jellyfin_api_key: document.getElementById('s-jf-key').value.trim(),
      jellyfin_user_id: document.getElementById('s-jf-user').value.trim(),
      jellyfin_library_id: document.getElementById('s-jf-lib').value.trim(),
      youtube_api_key: document.getElementById('s-yt-key').value.trim(),
      ytmusic_account_email: document.getElementById('s-ytm-email').value.trim(),
      ytmusic_bridge_url: document.getElementById('s-ytm-bridge').value.trim(),
      ytmusic_bridge_token: document.getElementById('s-ytm-bridge-token').value.trim(),
      ytmusic_cookie: document.getElementById('s-ytm-cookie').value.trim(),
      discovery_mode: document.getElementById('s-mode').value,
      lastfm_api_key: document.getElementById('s-lastfm-key').value.trim(),
      lastfm_username: document.getElementById('s-lastfm-user').value.trim(),
      lastfm_bias: document.getElementById('s-lastfm-bias').value,
      lastfm_period: document.getElementById('s-lastfm-period').value,
      lidarr_url: document.getElementById('s-lidarr-url').value.trim(),
      lidarr_api_key: document.getElementById('s-lidarr-key').value.trim(),
      lidarr_username: document.getElementById('s-lidarr-user').value.trim(),
      lidarr_password: document.getElementById('s-lidarr-pass').value,
      lidarr_root_folder: document.getElementById('s-lidarr-root').value,
      lidarr_quality_profile: document.getElementById('s-lidarr-quality').value,
      lidarr_metadata_profile: document.getElementById('s-lidarr-meta').value,
      lidarr_search_on_add: document.getElementById('s-lidarr-search').value,
      youtube_oauth_client_id: document.getElementById('s-yt-client-id').value.trim(),
      youtube_oauth_client_secret: document.getElementById('s-yt-client-secret').value.trim(),
      youtube_export_enabled: document.getElementById('s-yt-export').value,
      youtube_export_privacy: document.getElementById('s-yt-privacy').value,
      daily_track_count: document.getElementById('s-count').value,
      exclude_known_artists: document.getElementById('s-exclude-known').value,
    };

    const { data } = await api('api/settings.php?action=save', {
      method: 'POST',
      body: payload,
    });
    if (!data.ok) {
      showNotice('settings-notice', data.error || 'Failed to save settings.');
      return;
    }
    if (data.lastfm) renderLastFmStatus(data.lastfm);
    appState.lidarrSaved = {
      root: data.settings?.lidarr_root_folder || '',
      quality: data.settings?.lidarr_quality_profile || '',
      meta: data.settings?.lidarr_metadata_profile || '',
    };
    loadLidarrState();
    if (data.youtube) renderYouTubeStatus(data.youtube);
    const sync = data.lastfm_sync;
    if (sync && !sync.ok) {
      showNotice('settings-notice', `Settings saved. Last.fm: ${sync.error}`);
    } else if (sync && sync.ok) {
      showNotice('settings-notice', `Settings saved. Loaded ${Number(sync.count).toLocaleString()} artists from Last.fm.`);
    } else {
      showNotice('settings-notice', 'Settings saved and secrets encrypted.');
    }
  }

  /** Fills the root folder and profile menus; keeps the saved choice even before Lidarr answers. */
  function fillLidarrOptions(info) {
    const saved = appState.lidarrSaved || {};
    const fill = (id, defLabel, items, savedVal) => {
      const sel = document.getElementById(id);
      const cur = sel.value || savedVal;
      sel.innerHTML = '';
      sel.add(new Option(defLabel, ''));
      (items || []).forEach((it) => sel.add(new Option(it.label, it.value)));
      if (cur && ![...sel.options].some((o) => o.value === cur)) sel.add(new Option(`${cur} (saved)`, cur));
      sel.value = cur || '';
    };
    fill('s-lidarr-root', 'Lidarr default', info?.root_folders?.map((r) => ({ value: r.path, label: r.name ? `${r.name} (${r.path})` : r.path })), saved.root);
    fill('s-lidarr-quality', 'Root folder default', info?.quality_profiles?.map((p) => ({ value: String(p.id), label: p.name })), saved.quality);
    fill('s-lidarr-meta', 'Root folder default', info?.metadata_profiles?.map((p) => ({ value: String(p.id), label: p.name })), saved.meta);
  }

  async function testLidarr(saveFirst = true) {
    const status = document.getElementById('lidarr-status');
    if (saveFirst) await saveSettings();
    status.textContent = 'Connecting to Lidarr...';
    const { data } = await api('api/settings.php?action=test_lidarr', { method: 'POST', body: {} });
    if (!data.ok) {
      status.textContent = data.error || 'Could not connect to Lidarr.';
      return;
    }
    fillLidarrOptions(data);
    status.textContent = `Connected to Lidarr ${data.version} · ${data.root_folders.length} root folder${data.root_folders.length === 1 ? '' : 's'}.`;
  }

  function renderYouTubeStatus(st) {
    if (!st) return;
    appState.ytExport = !!st.export_enabled;
    if (appState.playlist) renderYouTubeButtons(appState.playlist);
    document.getElementById('s-yt-redirect').value = st.redirect_uri || '';
    const el = document.getElementById('yt-status');
    let text;
    if (st.connected && st.error) text = st.error;
    else if (st.connected) text = `Connected to ${st.channel || 'a YouTube account'}.${st.export_enabled ? ' New playlists are sent automatically.' : ' Sending is off.'}`;
    else if (st.error) text = st.error;
    else if (!st.has_client) text = 'Not connected. Enter the OAuth client ID and secret, save, then connect.';
    else text = 'Not connected. Press Connect YouTube account.';
    el.textContent = text;
    document.getElementById('yt-connect-btn').textContent = st.connected ? 'Reconnect' : 'Connect YouTube account';
    document.getElementById('yt-disconnect-btn').classList.toggle('hidden', !st.connected);
  }

  async function connectYouTube() {
    await saveSettings();
    window.location.href = 'api/youtube.php?action=connect';
  }

  async function disconnectYouTube() {
    const { data } = await api('api/youtube.php?action=disconnect', { method: 'POST', body: {} });
    if (data.ok) renderYouTubeStatus(data);
    showNotice('settings-notice', data.ok ? 'YouTube account disconnected.' : (data.error || 'Could not disconnect.'));
  }

  async function testJellyfin() {
    await saveSettings();
    showNotice('settings-notice', 'Testing Jellyfin connection...');
    const { data } = await api('api/settings.php?action=test_jellyfin', { method: 'POST', body: {} });
    if (!data.ok) {
      showNotice('settings-notice', data.error || 'Jellyfin connection failed.');
      return;
    }
    showNotice('settings-notice', `Connected to Jellyfin: ${data.server_name} (v${data.version})`);
  }

  async function loadUsers() {
    const { data } = await api('api/auth.php?action=users');
    if (!data.ok) return;
    const container = document.getElementById('users-list');
    container.innerHTML = (data.users || []).map((u) => {
      const isSelf = Number(u.id) === Number(appState.user?.id);
      const status = Number(u.is_active) === 1 ? 'ACTIVE' : 'DISABLED';
      return `
        <div class="user-row">
          <div class="track-title">${escapeHtml(u.username)}${isSelf ? ' (you)' : ''}</div>
          <div class="mono-xs muted">${escapeHtml(u.role)}</div>
          <div class="mono-xs muted">${status}</div>
          <div class="track-actions">
            ${!isSelf ? `<button type="button" class="btn btn-ghost btn-sm" data-toggle-user="${u.id}">${Number(u.is_active) === 1 ? 'Disable' : 'Enable'}</button>` : ''}
            ${!isSelf ? `<button type="button" class="btn btn-ghost btn-sm" data-delete-user="${u.id}">Remove</button>` : ''}
          </div>
        </div>
      `;
    }).join('');

    container.querySelectorAll('[data-toggle-user]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        await api('api/auth.php?action=toggle_user', { method: 'POST', body: { id: Number(btn.dataset.toggleUser) } });
        loadUsers();
      });
    });
    container.querySelectorAll('[data-delete-user]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        await api('api/auth.php?action=delete_user', { method: 'POST', body: { id: Number(btn.dataset.deleteUser) } });
        loadUsers();
      });
    });
  }

  // Header shadow: none at the top, fades in over the first ~90px of scrolling.
  function updateHeaderShadow() {
    const bar = document.getElementById('topbar');
    if (!bar) return;
    const y = window.scrollY || document.documentElement.scrollTop || 0;
    const t = Math.min(1, Math.max(0, (y - 6) / 90));
    bar.style.setProperty('--hdr-shadow', t.toFixed(3));
  }
  window.addEventListener('scroll', updateHeaderShadow, { passive: true });
  document.addEventListener('DOMContentLoaded', updateHeaderShadow);

  document.addEventListener('DOMContentLoaded', boot);
})();
