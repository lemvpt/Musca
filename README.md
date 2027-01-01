
<p align="center">
  <img src="assets/img/logo-mark.svg" width="44" alt="Musca logo">
</p>
<h1 align="center">MUSCA</h1>

> [!WARNING]
> **Coded with AI agent (Claude), use at your own risk. Provided for educational research. No warranties are provided.**

[![CC BY-SA 4.0](https://i.creativecommons.org/l/by-sa/4.0/88x31.png)](https://creativecommons.org/licenses/by-sa/4.0/)


# TL;DR

Get music recommendations based on your Jellyfin library.\
If you prefer more features, maybe try [DroppedNeedle](https://github.com/DroppedNeedle/DroppedNeedle) or [SoulSync](https://github.com/Nezreka/SoulSync).\
I built this because both felt overcomplicated, messy and unreliable.

---

# ABOUT

Musca is a small self-hosted web app that turns your Jellyfin music library into a daily discovery playlist. It learns what you already own, finds similar artists you don't have yet, checks each song really plays, and plays them in the browser. It runs on ordinary PHP hosting, with no cron job, no background worker and no Spotify account.<br>
Also works great on mobile.

<p>Why?<br>

I ditched Spotify long ago, but still went there for music recommendations. This allows me to completely forget about Spotify, and use my self-hosted setup for finding new music in an effortless way.
I built the tool for my own use, under my current setup, so it may not suit your purposes.
It will probably have little to no updates in the future.

You can easily fork this and adapt to your needs, if for example you prefer a Plex + Spotify setup.

You can use Musca as your player, there's no real need for a synced YouTube account. The only reason to include it is to enable playback in background on mobile, and with your phone locked, if you have Premium (or other alternatives).

There's a connection to Lidarr included: if you "add" an artist, they will be added and monitored there, according to preferences.


![The playlist screen with a track playing](screenshots/playlist.png)

More screenshots are in the [`screenshots/`](screenshots/) folder.

---

## Features

### Discovery playlist
- **Daily playlist:** the first visit of a new day (UTC) builds a fresh playlist automatically. The **Generate** button builds another at any time.
- **New artists first:** recommendations favour artists that are *not* already in your Jellyfin library. Each row says which of your artists it is similar to.
- **Several recommendation sources:** Last.fm similar artists (with a free API key), Deezer related artists and ListenBrainz / MusicBrainz (no key needed). **Auto** tries them in that order.
- **Last.fm bias (optional):** reads a Last.fm profile's most played artists and uses them to choose which artists seed the recommendations, from 0% to 100%.
- **Playback check:** a new song only joins the playlist after your browser has played a short test of it. Songs that can't be played are replaced automatically.
- **No repeats:** a song that was in any earlier playlist is never picked again, even as a remaster, live take or other version.
- **Studio versions first:** live recordings are only used when no studio version is found.
- **Seeds you can steer:** the seed artists are listed under each playlist. Click one to stop using it as a seed.
- **Works on cheap hosting:** generation runs in steps of about 60 seconds, so it stays under proxy time limits (for example Cloudflare's 100 seconds).

### Playlist screen
- Each song shows its artist, album and year (artist and year on phones), and its length. The total running time is shown under the title.
- The ••• menu on a song opens the artist on **YouTube** or **Bandcamp**, adds the song to your **favourites**, or **bans the artist**.
- The playlist menu lists the 10 newest playlists, with a link to the full archive.
- Each playlist keeps the number it was given when it was made (#01, #02 …). Numbers only go up and are never reused, even after a playlist is deleted.

### Player
- Plays through the YouTube embed (YouTube Music "Topic" tracks first), with a Spotify embed as a last resort. No YouTube or Spotify account is needed to listen.
- Desktop player bar with a seek bar you can drag, volume, and album art that enlarges on hover.
- Full-screen **Now Playing** screen on phones: swipe down to close, drag to seek. Large cover and buttons.
- Switching playlists while one plays never interrupts it: the player keeps playing its own list.
- **Keyboard (desktop):** <kbd>Space</kbd> plays and pauses, <kbd>←</kbd> / <kbd>→</kbd> go to the previous and next track, <kbd>↑</kbd> / <kbd>↓</kbd> change the volume, <kbd>M</kbd> mutes, <kbd>Page Up</kbd> / <kbd>Page Down</kbd> move between playlists, <kbd>B</kbd> bans the artist and <kbd>+</kbd> adds the artist to Lidarr. Change them in **Settings › Keymap**.
- **System media controls:** the browser and the operating system show the track, artist and cover. Media keys and lock-screen controls work.
- The playing row shows a play / pause button in place of its track number.
- Songs that stop working are shown greyed out and skipped instead of being deleted.

### Shuffle
- The shuffle icon in the header opens an endless queue of 20 songs from all playlists. Songs that end, or that you skip, remove or ban, are replaced at the bottom.
- The song playing is a large row with its cover, album, year, length and the playlist it came from. **Reshuffle** replaces the whole queue.

### Favourites
- The heart in the player (and on the Now Playing screen) saves the playing song; the ••• menu on a song does the same. Each user has their own favourites.
- The heart in the header opens the **Favourites** list: **Play** or **Shuffle**, sort by date added, artist, title or release year, and show all songs or 50 / 100 per page.
- Favourites stay when the playlist they came from is deleted.
- **Settings › History › Favourites** lists them, with **Export CSV**.

### Blacklist
- The ban button in the player offers **Disable track** or **Ban artist**. Blacklisted songs are greyed out, skipped, and never suggested again.
- **Settings › History › Blacklist** lists banned artists (**Recommendation**), excluded seeds (**Seed**) and disabled tracks. Filter by kind, unban one entry, or **Unban all**.

### Lidarr (optional)
- Connects to a self-hosted [Lidarr](https://lidarr.audio/). The **add** button in the player sends the playing artist to Lidarr, monitored, so their albums can be fetched.
- Shows a check mark when the artist is already in Lidarr. You choose the root folder, quality and metadata profiles, and whether Lidarr searches for missing albums straight away.

### YouTube Music (optional)
- Copies each new playlist into a connected YouTube account, as a private (or unlisted) playlist, so it can be played in the **YouTube Music app**. With YouTube Premium that includes background play and playback with the phone locked.
- With sending on, every playlist generated from then on is sent automatically as soon as it's ready, **once**: a playlist already sent is never sent again, even with several tabs or users open.
- A **YouTube Music** button on the playlist opens it there. Playlists made before sending was turned on get a **Send to YouTube** button under the playlist.
- Copies are named **Musca #07** after the playlist's number.
- Tracks you blacklist later are removed from the YouTube copy. Deleting a playlist in Musca deletes its YouTube copy too.
- Turned on or off in **Settings › Services › Youtube** ("Send New Playlists").

### Library and history
- **Jellyfin index:** a weekly scan of your Jellyfin music library (artists, tracks, genres), refreshed automatically when you visit after 7 days. Browse it in **Settings › Library**, sorted by tracks or by Last.fm plays.
- **Playlist history:** every generated playlist, plus **Export CSV** of all playlists. Admins can delete a playlist (trash button); the others keep their numbers.

### Administration
- Several user accounts with an admin role. There is no public sign-up: the admin adds users.
- **Staying signed in:** a session lasts 14 days from the last visit and is kept in Musca's private data folder. A "remember me" token signs the browser back in for up to 60 days. Both can be changed in `config/config.php` (`session.lifetime`, `session.remember_lifetime`).
- **Diagnostics** checks the server, Jellyfin, YouTube, Last.fm, the recommendation services, playback in your browser, and how long sign-ins last.
- **Logs** of library syncs and of errors reaching outside services (Jellyfin, YouTube, Last.fm, the recommendation engines, Lidarr, Google sign-in), with repeats counted on one line. Clear them all, or only entries older than a day.
- Installable as a web app (manifest and icons), with a mobile-friendly layout.

## Screenshots

All taken at 1280 × 960 with the settings fields left empty. Open the [`screenshots/`](screenshots/) folder to see them all:

| Screen | File |
| --- | --- |
| Playlist, with a track playing | [playlist.png](screenshots/playlist.png) |
| Blacklist choice from the player | [blacklist-popover.png](screenshots/blacklist-popover.png) |
| Playlist history | [history.png](screenshots/history.png) |
| Blacklist list | [blacklist.png](screenshots/blacklist.png) |
| Jellyfin library index | [library.png](screenshots/library.png) |
| Last.fm settings | [services-lastfm.png](screenshots/services-lastfm.png) |
| Lidarr settings | [services-lidarr.png](screenshots/services-lidarr.png) |
| Discovery settings | [discovery.png](screenshots/discovery.png) |

## Requirements

**Server**
- PHP **8.1 or newer** with these extensions: `pdo_sqlite` (or `pdo_mysql`), `curl`, `openssl`, `mbstring`, `json`.
- Apache (a `.htaccess` is included) or nginx (see [`nginx.conf.example`](nginx.conf.example)).
- **HTTPS.** Passwords and API keys pass through the browser.
- The server must be able to make outgoing HTTPS requests.
- SQLite works with no setup. MySQL / MariaDB is optional.
- PHP must be allowed to run for at least 150 seconds (`set_time_limit`). Each generation step uses about 60.

**Services**
- A **Jellyfin** server with a music library, and a Jellyfin **API key**.
- A **YouTube Data API v3 key** (free, from the Google Cloud console), or a self-hosted ytmusicapi bridge. Musca needs one of them to find playable videos.
- Optional:
  - a **Last.fm API key** and username;
  - a **Lidarr** server and API key;
  - a self-hosted **ytmusicapi** bridge (in place of, or as well as, the YouTube key);
  - a **Google OAuth client** (type "Web application", YouTube Data API v3 enabled) to send playlists to YouTube Music.

**Browser**
- A current desktop or mobile browser. The site must be served from a real domain: YouTube often refuses to embed videos on `localhost` or a bare IP address (error 150 / 153).

## Installation

1. **Copy the files** to your web server, either at the web root or in a subfolder (for example `/musca/`). Musca detects its own path.
2. **Protect the private folders.** Follow [Security notices](#security-notices) below before going further. At least:
   - **Apache:** the included `.htaccess` files block `app/`, `config/` and `data/`. Make sure `AllowOverride` lets them work.
   - **nginx:** add the `deny` rule from [`nginx.conf.example`](nginx.conf.example). nginx ignores `.htaccess`.
   - Better: move the data folder outside the web root and set `MUSCA_DATA_DIR` (see step 4).
3. **Make the data folder writable** by the web server user, for example `chmod 750 data`. Musca creates the SQLite database and an encryption key file (`.app_key`) there.
4. **Optional configuration** through environment variables (or by editing [`config/config.php`](config/config.php)):

   | Variable | Purpose |
   | --- | --- |
   | `MUSCA_DATA_DIR` | Path of the private data folder (default: `data/` next to the app) |
   | `MUSCA_APP_KEY` | 64 hex characters. Fixed encryption key, instead of the `.app_key` file |
   | `MUSCA_DB_DRIVER` | `sqlite` (default) or `mysql` |
   | `MUSCA_MYSQL_HOST`, `MUSCA_MYSQL_PORT`, `MUSCA_MYSQL_DB`, `MUSCA_MYSQL_USER`, `MUSCA_MYSQL_PASS` | MySQL / MariaDB connection |

5. **Create the admin account straight away.** Open the site: the first visitor is asked to create the administrator.
6. **Connect the services** in **Settings › Services**:
   - **Jellyfin:** server URL and API key, then **Test Connection**.
   - **Youtube:** YouTube Data API v3 key.
   - **Last.fm** (optional): username and API key.
   - **Lidarr** (optional): server URL and API key, then **Test connection** and choose the root folder and profiles.
   - **Send playlists to YouTube Music** (optional), under Youtube:
     1. In the [Google Cloud console](https://console.cloud.google.com/), enable the YouTube Data API v3 and create an OAuth client of type "Web application".
     2. Add the **Redirect URI** that Musca shows to the client's "Authorized redirect URIs".
     3. On the OAuth consent screen, add the Google account you'll connect as a test user.
     4. Enter the client ID and secret in Musca, press **Connect YouTube account**, and set **Send New Playlists** to On.
7. **Index your library:** **Settings › Library › Sync Now**.
8. **Check everything:** **Settings › Diagnostics**.
9. **Generate** your first playlist. Keep the tab open and in front while the playback check runs.
10. Add more people in **Settings › Users** if you like.

### Updating
Replace the code files and keep your data folder. The database schema updates itself on the next visit.

## Docker

Musca also runs as a container (PHP 8.3 with Apache), published as **`ghcr.io/lemvpt/musca`** for `amd64` and `arm64` (including Raspberry Pi and Apple Silicon). The database, encryption key and sign-in sessions live in the `/data` volume, so they survive updates.

Download [`compose.yaml`](compose.yaml) and start it:

```bash
docker compose up -d
```

Or without Compose:

```bash
docker run -d --name musca --restart unless-stopped -p 8080:80 -v musca-data:/data ghcr.io/lemvpt/musca:latest
```

Tags: `latest`, or a dated release such as `2026-12-22`. To build the image yourself instead, uncomment `build: .` in `compose.yaml` and run `docker compose up -d --build`.

Musca is then on port **8080**. Open it straight away and create the admin account, then carry on from step 6 of [Installation](#installation).

- **Put HTTPS in front.** Run it behind a reverse proxy (Caddy, Traefik, nginx Proxy Manager, Cloudflare Tunnel…) that sends `X-Forwarded-Proto` and `X-Forwarded-For`. Musca then marks its cookies secure and sees each visitor's real address for the sign-in limit. Set the proxy's timeout above 60 seconds: each generation step takes about that long.
- **Settings:** the environment variables in the table above go under `environment:` in [`compose.yaml`](compose.yaml). `MUSCA_DATA_DIR` is already set to `/data`.
- **Updating:** `docker compose pull && docker compose up -d`. The data volume is kept.
- **Backups:** copy the volume, for example `docker run --rm -v musca-data:/data -v "$PWD":/backup alpine tar czf /backup/musca-data.tgz -C /data .`. It holds the encryption key, so keep the backup private.
- **Jellyfin or Lidarr on the same machine:** use the host's LAN address, or put the containers on one Docker network and use their names (for example `http://jellyfin:8096`). `localhost` inside the container is the container itself.

## Mac app

The [`mac/`](mac/) folder has a small native app (Swift) that shows your Musca site in its own window. It needs macOS 14 or newer, on Apple Silicon or Intel, and a running Musca server: it asks for the address on first launch.

- **Media controls:** media keys, Control Centre and headphone buttons play, pause, skip and seek. macOS shows Musca's title, artist and cover.
- **Keeps playing** with the window closed. Click the Dock icon to bring the window back.
- **Playback** menu and Dock menu with play / pause, next and previous.
- Links open in your normal browser, and CSV exports are saved to Downloads.
- **Connect YouTube account** opens Google in your normal browser, because Google blocks sign-in inside app windows, then returns to the app. The server needs the same version of Musca as the app or newer.

To build it you need Xcode 16 or newer:

```bash
cd mac && ./build.sh
```

The app is then in `mac/build/Musca.app`, signed for use on your own Mac only. To share it, build with `SIGN_ID="Developer ID Application" ./build.sh` and have Apple notarize it. To change the icon, replace `icon.png` and run `swift make-icon.swift` before building.

## Security notices

Musca has **not** had a security review. It was written with an AI agent, so read the code before you trust it with anything important. Watch out for these in particular:

- **First visitor becomes admin.** A fresh install lets whoever opens it first create the administrator account, so create yours immediately after uploading.
- **YouTube Music cookie (optional):** pasting a YouTube Music cookie or headers gives Musca a **full Google session** for that account. Avoid it, or use a separate throwaway account.
- **Lidarr:**
  - The Lidarr API key gives full control of Lidarr.
  - The add button can start downloads, using disk space and bandwidth.
  - The optional username and password are sent as HTTP Basic authentication with every request, so use an `https://` Lidarr URL.
  - Only admins see the button.
- **YouTube account connection:**
  - Connecting gives Musca permission to **manage the whole YouTube account**: Google offers no narrower permission for creating playlists. The sign-in is kept, encrypted, in the data folder.
  - Use an account you're comfortable with, and disconnect it in Musca (or at [myaccount.google.com/permissions](https://myaccount.google.com/permissions)) when you no longer use it.
  - While your Google app is in "Testing" mode, Google ends the sign-in after **7 days**. Musca then asks you to connect again.
  - Every signed-in Musca user can send playlists to the connected account.
  - YouTube's free API allowance is 10,000 units a day. Adding one song costs 50, so a 40-song playlist uses about 2,050.
- **Admins choose where the server connects.** The Jellyfin, Lidarr and bridge URLs are fetched by the server itself, so an admin can make it contact any address, including ones on your internal network. Only give the admin role to people you trust.
- **Shared data between users:** the blacklist, excluded seeds, playlists and history are shared by every account. Any user can blacklist a track, ban an artist or exclude a seed for everyone. Favourites and keyboard shortcuts are per user.
- **Staying signed in:** anyone who gets hold of a browser's Musca cookies is signed in as that user for up to 60 days. Signing out ends it for that browser; disabling or deleting a user ends it everywhere.
- **Third parties see what you look up.** Artist and track names are sent to Deezer, ListenBrainz, MusicBrainz, Last.fm, YouTube, song.link (Odesli) and Spotify oEmbed, together with your server's IP address. Playback loads YouTube's and Spotify's embedded players in your browser, along with their cookies and tracking.
- **Sign-in limit per IP address:** 5 failed sign-ins lock that IP address out for 5 minutes. Behind a proxy or CDN, check that PHP sees the visitors' real addresses. Otherwise everyone shares the limit.
- **Exports and diagnostics reveal details.** The CSV export contains your listening history. The Diagnostics page shows server details. Both are only for signed-in users and admins: don't publish their output.
- **Embedding and terms of service:** you are responsible for using YouTube, Spotify, Last.fm and the other services within their terms.

## Project layout

```
api/            JSON endpoints (auth, playlist, shuffle, favourites, library, settings, diagnostics, lidarr, youtube)
app/            PHP classes: recommendation engine, source resolver, Jellyfin / Last.fm / Lidarr / YouTube clients, schema, crypto
assets/         CSS, JavaScript (app.js, player.js) and icons
config/         config.php: data folder, database, session and key settings
data/           private: database and encryption key (created at runtime, never commit it)
docker/         PHP and Apache settings for the Docker image (Dockerfile, compose.yaml at the top)
mac/            the Mac app (Swift)
screenshots/    screenshots for this README
index.php       the single-page app
```

## License

[![CC BY-SA 4.0](https://i.creativecommons.org/l/by-sa/4.0/88x31.png)](https://creativecommons.org/licenses/by-sa/4.0/)

This work is licensed under a [Creative Commons Attribution-ShareAlike 4.0 International License](https://creativecommons.org/licenses/by-sa/4.0/). You may share and adapt it, also commercially, if you give credit and release your changes under the same license. The full text is in [`LICENSE`](LICENSE).

Third-party names (Jellyfin, YouTube, Spotify, Last.fm, Lidarr, Deezer, ListenBrainz, MusicBrainz) belong to their owners. Musca is not affiliated with any of them.
