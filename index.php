<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

use Musca\App;

App::boot(true);
$csrf = App::$auth->csrfToken();
$hasUsers = App::$auth->hasAnyUsers();
$basePath = App::basePath();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <!-- YouTube's player refuses every video (error 153) unless it is told which site embeds it. Overrides a stricter server header. -->
  <meta name="referrer" content="strict-origin-when-cross-origin">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <base href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>">
  <title>MUSCA</title>
  <meta name="theme-color" content="#080808">
  <meta name="color-scheme" content="dark">
  <meta name="application-name" content="MUSCA">
  <meta name="apple-mobile-web-app-title" content="MUSCA">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <link rel="icon" href="assets/img/favicon.svg" type="image/svg+xml">
  <link rel="icon" href="assets/img/favicon-32.png" type="image/png" sizes="32x32">
  <link rel="icon" href="assets/img/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png" sizes="180x180">
  <link rel="manifest" href="manifest.webmanifest">
  <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="assets/css/style.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body>
  <div id="app" data-has-users="<?= $hasUsers ? '1' : '0' ?>">
    <!-- Top Header -->
    <header id="topbar" class="topbar hidden">
      <div class="topbar-inner">
        <a href="#playlist" class="brand brand-link" id="brand-home" aria-label="MUSCA — go to playlist"><img src="assets/img/logo-mark.svg" alt="" class="brand-mark" width="11" height="24"><span>MUSCA</span></a>
        <div class="topbar-nav">
        <button type="button" class="nav-link nav-icon nav-shuffle" id="nav-shuffle" data-route="shuffle" aria-label="Shuffle" title="Shuffle"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7h3.2c1.7 0 3.2.8 4.2 2.2l3.2 5.6c1 1.4 2.5 2.2 4.2 2.2H21"/><path d="M3 17h3.2c1.7 0 3.2-.8 4.2-2.2M13.6 9.2C14.6 7.8 16.1 7 17.8 7H21"/><path d="M18.2 4.2 21 7l-2.8 2.8"/><path d="M18.2 14.2 21 17l-2.8 2.8"/></svg></button>
        <button type="button" class="nav-link nav-icon nav-fav" id="nav-favs" data-route="favourites" aria-label="Favourites" title="Favourites"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.3s-7.6-4.6-8.9-9.6C2.3 7.4 4.4 4.3 7.6 4.3c1.9 0 3.4 1.1 4.4 2.7 1-1.6 2.5-2.7 4.4-2.7 3.2 0 5.3 3.1 4.5 6.4-1.3 5-8.9 9.6-8.9 9.6z"/></svg></button>
        <button type="button" class="nav-link nav-icon" id="nav-settings" data-route="settings" aria-label="Settings" title="Settings"><svg class="nav-ico-home hidden" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21V10.5L12 2.5l8 8V21z"/><path d="M7.5 17.25h9"/></svg><svg class="nav-ico-settings" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></button>
        </div>
      </div>
    </header>

    <!-- Auth Gate -->
    <main id="auth-view" class="auth-view hidden">
      <div class="auth-container">
        <div class="auth-header">
          <img src="assets/img/logo-mark.svg" alt="" class="auth-logo" width="44" height="100">
          <div class="brand">MUSCA</div>
          <p id="auth-subtitle" class="muted hidden"></p>
        </div>
        <form id="auth-form" class="form-stack">
          <div class="field">
            <label for="auth-username">Username</label>
            <input id="auth-username" name="username" type="text" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required minlength="3" maxlength="40">
          </div>
          <div class="field">
            <label for="auth-password">Password</label>
            <input id="auth-password" name="password" type="password" autocomplete="current-password" required minlength="8">
          </div>
          <div id="auth-error" class="inline-notice hidden"></div>
          <button type="submit" id="auth-submit" class="btn btn-primary">Sign in</button>
        </form>
      </div>
    </main>

    <!-- Main Workspace -->
    <main id="workspace" class="workspace hidden">
      <!-- PLAYLIST VIEW -->
      <section id="view-playlist" class="view hidden">
        <div class="section-head playlist-head">
          <div>
            <h1 id="pl-title">Daily Discovery</h1>
            <p class="pl-sub muted mono-sm"><span id="pl-runtime" class="hidden"></span><span id="pl-last-gen"></span></p>
          </div>
          <div class="playlist-actions">
            <div class="actions-row">
              <button type="button" id="pl-play-all" class="btn btn-primary btn-sm">
                <svg viewBox="0 0 24 24" width="12" height="12" fill="currentColor" aria-hidden="true"><path d="M6 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 6 4.5z"/></svg>
                Play
              </button>
              <button type="button" id="pl-regenerate" class="btn btn-primary btn-sm">Generate</button>
              <a id="pl-ytmusic" class="btn btn-ghost btn-sm btn-square hidden" target="_blank" rel="noopener" title="Open in YouTube Music" aria-label="Open this playlist in YouTube Music"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M10 8.6v6.8l5.6-3.4z" fill="currentColor" stroke="none"/></svg></a>
            </div>
            <div class="pl-picker" id="pl-picker">
              <button type="button" id="pl-picker-btn" class="pl-picker-btn" aria-haspopup="listbox" aria-expanded="false" aria-controls="pl-picker-menu" aria-label="Choose playlist">
                <span id="pl-picker-label">—</span>
                <svg viewBox="0 0 10 6" width="10" height="6" aria-hidden="true"><path d="M1 1l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
              </button>
              <ul id="pl-picker-menu" class="pl-picker-menu hidden" role="listbox" aria-label="Generated playlists" tabindex="-1"></ul>
            </div>
          </div>
        </div>

        <div id="pl-note" class="notice-line hidden"></div>
        <div id="pl-empty" class="empty-state hidden">
          <p id="pl-empty-msg" class="muted"></p>
          <div class="actions-row">
            <button type="button" id="pl-go-settings" class="btn btn-ghost btn-sm hidden">Open Settings</button>
            <button type="button" id="pl-sync-now" class="btn btn-primary btn-sm">Sync Jellyfin Library</button>
          </div>
        </div>

        <div id="pl-list" class="track-table" role="list"></div>

        <!-- How this playlist was made: engine + seed artists -->
        <div id="pl-meta" class="playlist-footer muted mono-sm"></div>
        <div class="playlist-yt">
          <button type="button" id="pl-ytsend" class="btn btn-ghost btn-sm hidden" title="Copy this playlist to the connected YouTube account">Send to YouTube</button>
        </div>
      </section>

      <!-- FAVOURITES VIEW: same rows as a playlist, with play / shuffle, sorting and pages -->
      <section id="view-favourites" class="view hidden">
        <div class="section-head playlist-head">
          <div>
            <h1>Favourites</h1>
            <p id="fav-sub" class="pl-sub muted mono-sm"></p>
          </div>
        <div class="playlist-actions fav-toolbar">
          <div class="actions-row">
            <button type="button" id="fav-play" class="btn btn-primary btn-sm" disabled>
              <svg viewBox="0 0 24 24" width="12" height="12" fill="currentColor" aria-hidden="true"><path d="M6 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 6 4.5z"/></svg>
              Play
            </button>
            <button type="button" id="fav-shuffle" class="btn btn-sm" disabled>
              <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 3h5v5"/><path d="M4 20 21 3"/><path d="M21 16v5h-5"/><path d="M15 15l6 6"/><path d="M4 4l5 5"/></svg>
              Shuffle
            </button>
          </div>
          <div class="fav-tools">
            <select id="fav-sort" class="select-sm" aria-label="Sort favourites">
              <option value="added_desc">Recently added</option>
              <option value="added_asc">Oldest added</option>
              <option value="artist">Artist A–Z</option>
              <option value="title">Title A–Z</option>
              <option value="year_desc">Newest release</option>
            </select>
            <select id="fav-per-page" class="select-sm" aria-label="Songs per page">
              <option value="all">All</option>
              <option value="50">50 per page</option>
              <option value="100">100 per page</option>
            </select>
          </div>
        </div>
        </div>
        <div id="fav-note" class="notice-line hidden"></div>
        <div id="fav-empty" class="empty-state hidden">
          <p class="muted">No favourites yet. Use the heart in the player, or the ••• menu on a song, to add one.</p>
        </div>
        <div id="fav-list" class="track-table" role="list"></div>
        <div id="fav-pager" class="fav-pager hidden">
          <button type="button" id="fav-prev" class="btn btn-ghost btn-sm">Previous</button>
          <span id="fav-page" class="mono-sm muted"></span>
          <button type="button" id="fav-next" class="btn btn-ghost btn-sm">Next</button>
        </div>
      </section>

      <!-- SHUFFLE VIEW: an endless queue of 20 songs from all playlists; the first one is the large row -->
      <section id="view-shuffle" class="view hidden">
        <div class="section-head playlist-head">
          <div>
            <h1>Shuffle</h1>
            <p id="shuf-sub" class="pl-sub muted mono-sm"></p>
          </div>
          <div class="playlist-actions">
            <div class="actions-row">
              <button type="button" id="shuf-play" class="btn btn-primary btn-sm" disabled>
                <svg viewBox="0 0 24 24" width="12" height="12" fill="currentColor" aria-hidden="true"><path d="M6 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 6 4.5z"/></svg>
                Play
              </button>
              <button type="button" id="shuf-reshuffle" class="btn btn-sm" title="Replace the whole queue" disabled>Reshuffle</button>
            </div>
          </div>
        </div>
        <div id="shuf-note" class="notice-line hidden"></div>
        <div id="shuf-empty" class="empty-state hidden"><p class="muted">No songs to shuffle yet. Generate a playlist first.</p></div>
        <div id="shuf-list" class="track-table shuf-list" role="list"></div>
      </section>

      <!-- SETTINGS VIEW -->
      <section id="view-settings" class="view hidden">
        <div class="section-head">
          <div>
            <h1>Settings</h1>
          </div>
        </div>

        <div class="library-top-tabs settings-tabs">
          <div class="tabs tabs-scroll" role="tablist" aria-label="Settings sections">
            <button type="button" class="tab active" role="tab" data-settings-tab="history">History</button>
            <button type="button" class="tab" role="tab" data-settings-tab="library">Library</button>
            <button type="button" class="tab admin-only" role="tab" data-settings-tab="services">Services</button>
            <button type="button" class="tab admin-only" role="tab" data-settings-tab="discovery">Discovery</button>
            <button type="button" class="tab admin-only" role="tab" data-settings-tab="logs">Logs</button>
            <button type="button" class="tab admin-only" role="tab" data-settings-tab="users">Users</button>
            <button type="button" class="tab" role="tab" data-settings-tab="keymap">Keymap</button>
            <button type="button" class="tab" role="tab" data-settings-tab="account">Account</button>
            <button type="button" class="tab admin-only" role="tab" data-settings-tab="diagnostics">Diagnostics</button>
          </div>
        </div>

        <!-- Services sub-tabs -->
        <div class="subtabs services-subtabs admin-only hidden">
          <div class="tabs" role="tablist" aria-label="Services">
            <button type="button" class="tab" role="tab" data-settings-tab="jellyfin">Jellyfin</button>
            <button type="button" class="tab" role="tab" data-settings-tab="youtube">Youtube</button>
            <button type="button" class="tab" role="tab" data-settings-tab="lastfm">Last.fm</button>
            <button type="button" class="tab" role="tab" data-settings-tab="lidarr">Lidarr</button>
          </div>
        </div>

        <div id="settings-notice" class="notice-line hidden"></div>

        <!-- Account (every user) -->
        <div class="settings-group settings-panel hidden" data-settings-panel="account">
          <div class="group-head">
            <div>
              <h2>Account</h2>
              <p class="help-text">Signed in as <span id="user-label" class="mono"></span></p>
            </div>
            <button type="button" id="logout-btn" class="btn btn-ghost btn-sm">Sign out</button>
          </div>
        </div>

        <!-- Keymap (every user) -->
        <div class="settings-group settings-panel hidden" data-settings-panel="keymap">
          <div class="group-head">
            <div>
              <h2>Keymap</h2>
              <p class="help-text">Keyboard shortcuts for the player. Click a key, then press the new one. Backspace removes a shortcut, Escape cancels.</p>
            </div>
            <button type="button" id="keymap-reset" class="btn btn-ghost btn-sm">Reset to defaults</button>
          </div>
          <p id="keymap-note" class="help-text mono-sm" aria-live="polite"></p>
          <div id="keymap-list" class="keymap-list"></div>
          <p class="help-text">In Settings, the arrow and page keys used for volume and playlists scroll the page as usual.</p>
        </div>

        <!-- History (every user) -->
        <div class="settings-panel" data-settings-panel="history">
          <div class="subtabs history-subtabs">
            <div class="tabs" role="tablist" aria-label="History">
              <button type="button" class="tab active" role="tab" aria-selected="true" data-history-tab="playlists">Playlists</button>
              <button type="button" class="tab" role="tab" aria-selected="false" data-history-tab="favourites">Favourites</button>
              <button type="button" class="tab" role="tab" aria-selected="false" data-history-tab="blacklist">Blacklist</button>
            </div>
          </div>

          <div data-history-panel="playlists">
            <div class="group-head">
              <div>
                <h2>Playlists</h2>
                <p id="history-meta" class="help-text mono-sm">Every generated recommendations playlist, newest first.</p>
              </div>
              <a id="history-export" class="btn btn-sm" href="api/library.php?action=history_csv" download>Export CSV</a>
            </div>
            <div id="history-list" class="track-table"></div>
          </div>

          <div data-history-panel="favourites" class="hidden">
            <div class="group-head">
              <div>
                <h2>Favourites</h2>
                <p id="favs-history-meta" class="help-text mono-sm">Songs you mark with the heart, newest first.</p>
              </div>
              <a id="favs-export" class="btn btn-sm" href="api/favourites.php?action=csv" download>Export CSV</a>
            </div>
            <div id="favs-history-list" class="track-table"></div>
          </div>

          <div data-history-panel="blacklist" class="hidden">
            <div class="group-head">
              <div>
                <h2>Blacklist</h2>
                <p id="blacklist-meta" class="help-text mono-sm">Disabled tracks and banned artists are never suggested again; excluded seeds are never used to find new ones.</p>
              </div>
              <div class="blacklist-tools">
                <select id="blacklist-filter" class="select-sm hidden" aria-label="Show">
                  <option value="all">All</option>
                  <option value="seed">Seed</option>
                  <option value="artist">Recommendation</option>
                  <option value="track">Track</option>
                </select>
                <button type="button" id="blacklist-clear" class="btn btn-sm hidden">Unban all</button>
              </div>
            </div>
            <div id="blacklist-list" class="track-table"></div>
          </div>
        </div>

        <!-- Library (every user) -->
        <div class="settings-panel hidden" data-settings-panel="library">
          <div id="lib-panel-jellyfin">
            <div class="group-head">
              <div>
                <h2>Jellyfin Index</h2>
                <p id="lib-stats" class="help-text mono-sm">Loading index...</p>
              </div>
              <button type="button" id="lib-sync-btn" class="btn btn-primary btn-sm">Sync Now</button>
            </div>

            <div id="lib-notice" class="notice-line hidden"></div>

            <div class="toolbar">
              <div class="tabs">
                <button type="button" class="tab active" data-lib-tab="artists">Artists</button>
                <button type="button" class="tab" data-lib-tab="tracks">Tracks</button>
              </div>
              <div class="toolbar-right">
                <select id="lib-sort" class="select-sm hidden" aria-label="Sort artists">
                  <option value="tracks">Most songs</option>
                  <option value="plays">Most played</option>
                </select>
                <input type="search" id="lib-search" placeholder="Filter artists, tracks, genres..." class="search-input">
              </div>
            </div>

            <div id="lib-list" class="track-table"></div>

            <div id="lib-pagination" class="pagination hidden">
              <button type="button" id="lib-prev" class="btn btn-ghost btn-sm">Previous</button>
              <span id="lib-page-info" class="mono-sm muted"></span>
              <button type="button" id="lib-next" class="btn btn-ghost btn-sm">Next</button>
            </div>
          </div>
        </div>

        <div id="settings-admin" class="admin-only">

        <form id="settings-form" class="settings-stack">
          <!-- Jellyfin -->
          <div class="settings-group settings-panel hidden" data-settings-panel="jellyfin">
            <div class="group-head">
              <h2>Jellyfin Server</h2>
              <button type="button" id="test-jellyfin-btn" class="btn btn-ghost btn-sm">Test Connection</button>
            </div>
            <div class="grid-2">
              <div class="field">
                <label for="s-jf-url">Server URL</label>
                <input id="s-jf-url" type="url" placeholder="https://jellyfin.example.com">
              </div>
              <div class="field">
                <label for="s-jf-key">API Key</label>
                <input id="s-jf-key" type="password" placeholder="Enter Jellyfin API key">
              </div>
              <div class="field">
                <label for="s-jf-user">User ID (optional)</label>
                <input id="s-jf-user" type="text" placeholder="Leave blank for server-wide">
              </div>
              <div class="field">
                <label for="s-jf-lib">Music Library Parent ID (optional)</label>
                <input id="s-jf-lib" type="text" placeholder="Optional specific folder ID">
              </div>
            </div>
          </div>

          <!-- YouTube & YouTube Music -->
          <div class="settings-group settings-panel hidden" data-settings-panel="youtube">
            <div class="group-head">
              <h2>YouTube Music &amp; YouTube</h2>
            </div>
            <p class="help-text">
              Google provides no official YouTube Music API or web embed SDK. Musca prioritizes YouTube Music Art Tracks (<code>- Topic</code> / <code>Provided to YouTube</code>) via YouTube Data API v3, or an optional self-hosted <code>ytmusicapi</code> bridge using your stored YouTube Music cookie, then falls back to YouTube and an unauthenticated Spotify Embed fallback.
            </p>
            <div class="grid-2">
              <div class="field">
                <label for="s-yt-key">YouTube Data API v3 Key</label>
                <input id="s-yt-key" type="password" placeholder="AIza...">
              </div>
              <div class="field">
                <label for="s-ytm-email">YouTube Music Account (reference)</label>
                <input id="s-ytm-email" type="text" placeholder="account@gmail.com">
              </div>
              <div class="field">
                <label for="s-ytm-bridge">ytmusicapi Bridge URL (optional)</label>
                <input id="s-ytm-bridge" type="url" placeholder="https://ytm-bridge.example.com">
              </div>
              <div class="field">
                <label for="s-ytm-bridge-token">Bridge Bearer Token (optional)</label>
                <input id="s-ytm-bridge-token" type="password" placeholder="Optional bridge secret">
              </div>
            </div>
            <div class="field">
              <label for="s-ytm-cookie">YouTube Music Auth Cookie / Headers JSON (optional, encrypted)</label>
              <textarea id="s-ytm-cookie" rows="2" placeholder="Paste cookie string or ytmusicapi headers JSON if using bridge"></textarea>
            </div>

            <div class="group-head yt-export-head">
              <h2>Send playlists to YouTube Music</h2>
              <div class="actions-row">
                <button type="button" id="yt-disconnect-btn" class="btn btn-ghost btn-sm hidden">Disconnect</button>
                <button type="button" id="yt-connect-btn" class="btn btn-ghost btn-sm">Connect YouTube account</button>
              </div>
            </div>
            <p class="help-text">
              Copies each new playlist into a YouTube account, so it can be played in the YouTube Music app, including in the background and with the phone locked on YouTube Premium. Needs an OAuth client (type "Web application") from the Google Cloud console with the YouTube Data API v3 enabled. Add the redirect URI below to it, then connect the account.
            </p>
            <p id="yt-status" class="help-text mono-sm">Not connected.</p>
            <div class="grid-2">
              <div class="field">
                <label for="s-yt-client-id">OAuth Client ID</label>
                <input id="s-yt-client-id" type="text" placeholder="1234-abc.apps.googleusercontent.com" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
              </div>
              <div class="field">
                <label for="s-yt-client-secret">OAuth Client Secret</label>
                <input id="s-yt-client-secret" type="password" placeholder="GOCSPX-..." autocomplete="off">
              </div>
              <div class="field">
                <label for="s-yt-redirect">Redirect URI (copy into Google Cloud)</label>
                <input id="s-yt-redirect" type="text" readonly>
              </div>
              <div class="field">
                <label for="s-yt-export">Send New Playlists</label>
                <select id="s-yt-export">
                  <option value="0">Off</option>
                  <option value="1">On</option>
                </select>
              </div>
              <div class="field">
                <label for="s-yt-privacy">Playlist Visibility</label>
                <select id="s-yt-privacy">
                  <option value="private">Private</option>
                  <option value="unlisted">Unlisted</option>
                </select>
              </div>
            </div>
          </div>

          <!-- Last.fm -->
          <div class="settings-group settings-panel hidden" data-settings-panel="lastfm">
            <div class="group-head">
              <h2>Last.fm</h2>
              <button type="button" id="lastfm-sync-btn" class="btn btn-ghost btn-sm">Refresh</button>
            </div>
            <p class="help-text">
              Reads a Last.fm profile's most played artists over the chosen time range. Use them to sort the Jellyfin index by plays, and to steer which artists seed the recommendations. Refreshed automatically once a day.
            </p>
            <p id="lastfm-status" class="help-text mono-sm">Not connected.</p>
            <div class="grid-2">
              <div class="field">
                <label for="s-lastfm-user">Last.fm Username</label>
                <input id="s-lastfm-user" type="text" placeholder="your-lastfm-name" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="64">
              </div>
              <div class="field">
                <label for="s-lastfm-key">Last.fm API Key</label>
                <input id="s-lastfm-key" type="password" placeholder="Required to read listening history">
              </div>
              <div class="field">
                <label for="s-lastfm-period">Most Played Over</label>
                <select id="s-lastfm-period">
                  <option value="overall">All time</option>
                  <option value="12month">Last year</option>
                  <option value="1month">Last month</option>
                </select>
              </div>
              <div class="field">
                <label for="s-lastfm-bias">Recommendation Bias</label>
                <select id="s-lastfm-bias">
                  <option value="0">Off</option>
                  <option value="10">10%</option>
                  <option value="20">20%</option>
                  <option value="30">30%</option>
                  <option value="40">40%</option>
                  <option value="50">50%</option>
                  <option value="60">60%</option>
                  <option value="70">70%</option>
                  <option value="80">80%</option>
                  <option value="90">90%</option>
                  <option value="100">100%</option>
                </select>
              </div>
            </div>
          </div>

          <!-- Lidarr -->
          <div class="settings-group settings-panel hidden" data-settings-panel="lidarr">
            <div class="group-head">
              <h2>Lidarr</h2>
              <button type="button" id="lidarr-test-btn" class="btn btn-ghost btn-sm">Test connection</button>
            </div>
            <p class="help-text">
              Connects to a self-hosted Lidarr. The add button in the player sends the playing artist to Lidarr, monitored, so new and missing albums are fetched. Username and password are only needed if a proxy in front of Lidarr asks for a login.
            </p>
            <p id="lidarr-status" class="help-text mono-sm">Not connected.</p>
            <div class="grid-2">
              <div class="field">
                <label for="s-lidarr-url">Server URL</label>
                <input id="s-lidarr-url" type="url" placeholder="https://lidarr.example.com" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
              </div>
              <div class="field">
                <label for="s-lidarr-key">API Key</label>
                <input id="s-lidarr-key" type="password" placeholder="Lidarr › Settings › General" autocomplete="off">
              </div>
              <div class="field">
                <label for="s-lidarr-user">Username (optional)</label>
                <input id="s-lidarr-user" type="text" placeholder="Only for a proxy login" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" maxlength="128">
              </div>
              <div class="field">
                <label for="s-lidarr-pass">Password (optional)</label>
                <input id="s-lidarr-pass" type="password" placeholder="Only for a proxy login" autocomplete="new-password">
              </div>
              <div class="field">
                <label for="s-lidarr-root">Root Folder</label>
                <select id="s-lidarr-root"><option value="">Lidarr default</option></select>
              </div>
              <div class="field">
                <label for="s-lidarr-quality">Quality Profile</label>
                <select id="s-lidarr-quality"><option value="">Root folder default</option></select>
              </div>
              <div class="field">
                <label for="s-lidarr-meta">Metadata Profile</label>
                <select id="s-lidarr-meta"><option value="">Root folder default</option></select>
              </div>
              <div class="field">
                <label for="s-lidarr-search">When Added</label>
                <select id="s-lidarr-search">
                  <option value="1">Search for missing albums</option>
                  <option value="0">Monitor only</option>
                </select>
              </div>
            </div>
          </div>

          <!-- Discovery Engine & Automation -->
          <div class="settings-group settings-panel hidden" data-settings-panel="discovery">
            <div class="group-head">
              <h2>Discovery Engine &amp; Schedule</h2>
            </div>
            <p class="help-text">
              Runs without server cron: opening Musca automatically generates today's playlist if missing and refreshes the Jellyfin index when 7+ days have elapsed. You can also trigger generation at any time using Generate.
            </p>
            <div class="grid-2">
              <div class="field">
                <label for="s-mode">Recommendation Engine</label>
                <select id="s-mode">
                  <option value="auto">Auto (Last.fm -> Deezer -> ListenBrainz/MB)</option>
                  <option value="deezer">Deezer Related Artists (no key required)</option>
                  <option value="lastfm">Last.fm Similar Artists</option>
                  <option value="open">ListenBrainz + MusicBrainz (no key required)</option>
                </select>
              </div>
              <div class="field">
                <label for="s-count">Daily Playlist Size</label>
                <input id="s-count" type="number" min="5" max="40" value="20">
              </div>
              <div class="field">
                <label for="s-exclude-known">Artist Discovery Filter</label>
                <select id="s-exclude-known">
                  <option value="1">Prioritize new artists not in Jellyfin</option>
                  <option value="0">Allow new songs by existing Jellyfin artists</option>
                </select>
              </div>
            </div>
          </div>

          <div class="actions-row settings-actions">
            <button type="submit" class="btn btn-primary">Save Settings</button>
          </div>
        </form>

        <!-- Authorized Users -->
        <div class="settings-group settings-panel hidden" data-settings-panel="users">
          <div class="group-head">
            <h2>Authorized Users</h2>
          </div>
          <form id="create-user-form" class="inline-user-form">
            <input id="nu-username" type="text" placeholder="Username" required minlength="3" maxlength="40">
            <input id="nu-password" type="password" placeholder="Password (min 8 chars)" required minlength="8">
            <select id="nu-role">
              <option value="user">User</option>
              <option value="admin">Admin</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Add User</button>
          </form>
          <div id="users-list" class="track-table"></div>
        </div>

        <!-- Sync log -->
        <div class="settings-group settings-panel hidden" data-settings-panel="logs">
          <div class="group-head">
            <h2>Service Errors</h2>
            <div class="actions-row">
              <button type="button" class="btn btn-ghost btn-sm" data-logs-clear="old">Clear older than 1 day</button>
              <button type="button" class="btn btn-ghost btn-sm btn-danger" data-logs-clear="all">Clear all</button>
            </div>
          </div>
          <p class="help-text">Problems reaching Jellyfin, YouTube, Last.fm, the recommendation engines (Deezer, ListenBrainz, MusicBrainz), Spotify, song.link, Lidarr and Google sign-in. The same error within an hour is counted on one line.</p>
          <div id="service-errors" class="log-list mono-sm muted"></div>

          <div class="group-head log-sync-head">
            <h2>Sync Log</h2>
          </div>
          <div id="settings-logs" class="log-list mono-sm muted"></div>
        </div>

        <!-- Diagnostics -->
        <div class="settings-group settings-panel hidden" data-settings-panel="diagnostics">
          <div class="group-head">
            <div>
              <h2>Diagnostics</h2>
              <p class="help-text">Checks everything the recommendations depend on: this server, Jellyfin, YouTube, Last.fm, the recommendation services, and playback in this browser.</p>
            </div>
            <button type="button" id="diag-run" class="btn btn-primary btn-sm">Run checks</button>
          </div>
          <p id="diag-summary" class="help-text mono-sm" aria-live="polite"></p>
          <div id="diag-results" class="diag-results"></div>
        </div>
        </div><!-- /settings-admin -->
      </section>
    </main>

    <!-- Embed Frame Drawer (compact, toggleable) -->
    <div id="embed-drawer" class="embed-drawer hidden">
      <div class="embed-header">
        <span id="embed-title" class="mono-sm muted">Player Frame</span>
        <button type="button" id="embed-close" class="btn btn-ghost btn-sm">Hide</button>
      </div>
      <div id="yt-player-host"></div>
      <div id="sp-embed-host"></div>
    </div>

    <!-- Sticky Bottom Player Bar -->
    <footer id="player-bar" class="player-bar hidden">
      <div class="player-progress-wrap" id="player-seek-bar" title="Seek">
        <div class="player-progress-fill" id="player-progress-fill"></div>
      </div>
      <div class="player-inner">
        <div class="player-left">
          <div class="player-art-wrap" id="player-art-wrap">
            <img id="player-art-img" class="player-art hidden" alt="Album art">
            <div id="player-art-placeholder" class="player-art player-art-empty" aria-hidden="true">
              <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"/>
                <circle cx="12" cy="12" r="2"/>
              </svg>
            </div>
            <div id="player-art-zoom" class="player-art-zoom hidden">
              <img id="player-art-zoom-img" alt="Album art preview">
            </div>
          </div>
          <div class="player-meta">
            <div id="p-title" class="player-title">Select a track</div>
            <div class="player-sub">
              <span id="p-artist" class="muted"></span>
              <span id="p-source" class="mono-xs muted"></span>
            </div>
          </div>
        </div>
        <div class="player-controls">
          <button type="button" id="p-prev" class="btn btn-ghost btn-icon" title="Previous" aria-label="Previous">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor">
              <path d="M19 5.5v13a1 1 0 0 1-1.55.83L8 13.1v5.4a1 1 0 0 1-2 0v-13a1 1 0 0 1 2 0v5.4l9.45-6.23A1 1 0 0 1 19 5.5z"/>
            </svg>
          </button>
          <button type="button" id="p-toggle" class="btn btn-primary btn-icon btn-icon-lg" title="Play" aria-label="Play">
            <svg id="p-icon-play" viewBox="0 0 24 24" width="18" height="18" fill="currentColor">
              <path d="M6 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 6 4.5z"/>
            </svg>
            <svg id="p-icon-pause" class="hidden" viewBox="0 0 24 24" width="18" height="18" fill="currentColor">
              <rect x="6" y="4.5" width="4" height="15" rx="1"/>
              <rect x="14" y="4.5" width="4" height="15" rx="1"/>
            </svg>
          </button>
          <button type="button" id="p-next" class="btn btn-ghost btn-icon" title="Next" aria-label="Next">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor">
              <path d="M5 5.5v13a1 1 0 0 0 1.55.83L16 13.1v5.4a1 1 0 0 0 2 0v-13a1 1 0 0 0-2 0v5.4L6.55 4.67A1 1 0 0 0 5 5.5z"/>
            </svg>
          </button>
        </div>
        <div class="player-right">
          <button type="button" id="p-fav" class="btn btn-ghost btn-icon fav-btn" title="Add to favourites" aria-label="Add to favourites" aria-pressed="false" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.3s-7.6-4.6-8.9-9.6C2.3 7.4 4.4 4.3 7.6 4.3c1.9 0 3.4 1.1 4.4 2.7 1-1.6 2.5-2.7 4.4-2.7 3.2 0 5.3 3.1 4.5 6.4-1.3 5-8.9 9.6-8.9 9.6z"/></svg></button>
          <button type="button" id="p-lidarr" class="btn btn-ghost btn-icon lidarr-btn admin-only hidden" title="Add artist to Lidarr" aria-label="Add artist to Lidarr" disabled><svg class="ico-add" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 8v8M8 12h8"/></svg><svg class="ico-done" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M8.5 12.2l2.4 2.4 4.6-4.8"/></svg></button>
          <button type="button" id="p-ban" class="btn btn-ghost btn-icon ban-btn" title="Blacklist" aria-label="Blacklist this track" aria-haspopup="dialog" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M6 6l12 12"/></svg></button>
          <span id="p-time" class="mono-xs muted">0:00 / 0:00</span>
          <button type="button" id="p-mute" class="mute-btn" title="Mute" aria-label="Mute" aria-pressed="false"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6 9H3v6h3l5 4V5z" fill="currentColor"/><g class="ico-sound"><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.5 5.5a9 9 0 0 1 0 13"/></g><path class="ico-muted" d="M16 9.5l5 5M21 9.5l-5 5"/></svg></button>
          <input type="range" id="p-volume" min="0" max="100" value="85" aria-label="Volume" class="volume-slider">
        </div>
      </div>
    </footer>

    <!-- Mobile "Now Playing" sheet: opened by tapping the player bar, closed with X or a swipe down -->
    <div id="np-sheet" class="np-sheet hidden" role="dialog" aria-modal="true" aria-label="Now playing" aria-hidden="true">
      <div class="np-grabber" aria-hidden="true"></div>
      <div class="np-top">
        <span class="np-label mono-xs muted">Now playing</span>
        <button type="button" id="np-close" class="np-close" aria-label="Close now playing">
          <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
        </button>
      </div>
      <div class="np-art-wrap">
        <div class="np-art-frame">
          <img id="np-art" class="np-art hidden" alt="Album art">
          <div id="np-art-empty" class="np-art np-art-empty" aria-hidden="true">
            <img src="assets/img/logo-mark.svg" alt="" width="44" height="100">
          </div>
        </div>
      </div>
      <div class="np-meta-row">
        <div class="np-meta">
          <div id="np-title" class="np-title">Select a track</div>
          <div id="np-artist" class="np-artist"></div>
        </div>
      </div>
      <div class="np-progress">
        <div id="np-seek" class="np-seek"><div id="np-seek-fill" class="np-seek-fill"></div></div>
        <div class="np-times mono-sm"><span id="np-cur">0:00</span><span id="np-dur">0:00</span></div>
      </div>
      <div class="np-controls">
        <button type="button" id="np-prev" class="np-btn" aria-label="Previous">
          <svg viewBox="0 0 24 24" width="40" height="40" fill="currentColor" aria-hidden="true"><path d="M19 5.5v13a1 1 0 0 1-1.55.83L8 13.1v5.4a1 1 0 0 1-2 0v-13a1 1 0 0 1 2 0v5.4l9.45-6.23A1 1 0 0 1 19 5.5z"/></svg>
        </button>
        <button type="button" id="np-toggle" class="np-btn np-btn-main" aria-label="Play">
          <svg id="np-icon-play" viewBox="0 0 24 24" width="44" height="44" fill="currentColor" aria-hidden="true"><path d="M6 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 6 4.5z"/></svg>
          <svg id="np-icon-pause" class="hidden" viewBox="0 0 24 24" width="44" height="44" fill="currentColor" aria-hidden="true"><rect x="6" y="4.5" width="4" height="15" rx="1"/><rect x="14" y="4.5" width="4" height="15" rx="1"/></svg>
        </button>
        <button type="button" id="np-next" class="np-btn" aria-label="Next">
          <svg viewBox="0 0 24 24" width="40" height="40" fill="currentColor" aria-hidden="true"><path d="M5 5.5v13a1 1 0 0 0 1.55.83L16 13.1v5.4a1 1 0 0 0 2 0v-13a1 1 0 0 0-2 0v5.4L6.55 4.67A1 1 0 0 0 5 5.5z"/></svg>
        </button>
      </div>
      <div class="np-actions">
        <button type="button" id="np-fav" class="np-ban fav-btn" aria-label="Add to favourites" aria-pressed="false" disabled><svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.3s-7.6-4.6-8.9-9.6C2.3 7.4 4.4 4.3 7.6 4.3c1.9 0 3.4 1.1 4.4 2.7 1-1.6 2.5-2.7 4.4-2.7 3.2 0 5.3 3.1 4.5 6.4-1.3 5-8.9 9.6-8.9 9.6z"/></svg></button>
        <button type="button" id="np-lidarr" class="np-ban lidarr-btn admin-only hidden" aria-label="Add artist to Lidarr" disabled><svg class="ico-add" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 8v8M8 12h8"/></svg><svg class="ico-done" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M8.5 12.2l2.4 2.4 4.6-4.8"/></svg></button>
        <button type="button" id="np-ban" class="np-ban ban-btn" aria-label="Blacklist this track" aria-haspopup="dialog" disabled><svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M6 6l12 12"/></svg></button>
      </div>
    </div>
  </div>

  <!-- Blacklist choice, placed next to the button that opened it -->
  <div id="ban-pop" class="ban-pop hidden" role="dialog" aria-label="Blacklist">
    <div class="ban-pop-head">
      <div id="ban-pop-title" class="ban-pop-title"></div>
      <div id="ban-pop-artist" class="ban-pop-artist muted"></div>
    </div>
    <div class="ban-pop-actions">
      <button type="button" class="btn btn-sm" data-ban-scope="track">Disable track</button>
      <button type="button" class="btn btn-sm btn-danger" data-ban-scope="artist">Ban artist</button>
    </div>
  </div>

  <!-- ••• menu of a song row -->
  <div id="row-menu" class="row-menu hidden" role="menu" aria-label="Song options">
    <a role="menuitem" data-menu="youtube" target="_blank" rel="noopener">YouTube</a>
    <a role="menuitem" data-menu="bandcamp" target="_blank" rel="noopener">Bandcamp</a>
    <button type="button" role="menuitem" data-menu="fav">Add favourite</button>
    <button type="button" role="menuitem" data-menu="ban" class="row-menu-danger">Ban artist</button>
  </div>

  <!-- Seed choice, placed next to the seed name that opened it -->
  <div id="seed-pop" class="ban-pop seed-pop hidden" role="dialog" aria-label="Seed artist">
    <div class="ban-pop-head">
      <div id="seed-pop-title" class="ban-pop-title"></div>
      <div id="seed-pop-sub" class="seed-pop-sub muted"></div>
    </div>
    <div class="seed-pop-actions">
      <button type="button" class="btn btn-sm" data-seed-action></button>
    </div>
  </div>

  <script src="assets/js/player.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/player.js') ?>"></script>
  <script src="assets/js/app.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
