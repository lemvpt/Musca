# Changelog

## 2027-01-01 (v1.22.2)

### Changed
- Shuffle on phones: the first row has a cover the size of the others and shows the title, artist, album and year in full, wrapped instead of cut off. Only the heart is shown beside them; add and ban are in the full-screen player.
- Phones: twice the space between the header and the page title, on every page.

## 2027-01-01 (v1.22.1)

### Changed
- Shuffle: the large first row lines up with the rows below it. It shows its number, 01, the cover starts at the same edge as the small covers, and the favourite, add and ban buttons form a column above the remove buttons.
- Shuffle: the running time and song count under the page title are gone.

## 2027-01-01 (v1.22.0)

### New
- **Shuffle:** a page with an endless queue of 20 songs drawn from all playlists, opened from the new header icon. Songs that end, or that you skip, remove or ban, are replaced at the bottom. **Reshuffle** replaces the whole queue.
- The first song of the shuffle is a large row with its cover, details and the favourite, add and ban buttons. When the song changes it rolls up like a blind while the next one opens into place.
- **Keyboard shortcuts** for volume, mute, moving between playlists, banning the artist and adding the artist to Lidarr, next to the existing play / pause, previous and next.
- **Settings › Keymap:** change or remove any shortcut. Each user has their own.
- The speaker icon in the player mutes and unmutes.

## 2026-12-27 (v1.21.3)

### Fixed
- The same playlist could be sent to YouTube more than once, often leaving an empty copy behind. Musca now looks at what is on YouTube before sending: a copy with songs is kept, an empty one is replaced, and a new one is made only when there is none.
- Failed or unanswered requests to YouTube no longer lead to a second copy, and a playlist whose songs are all refused is not left empty on YouTube.
- The page no longer says a playlist was sent while it is still being sent.

## 2026-12-24 (v1.21.2)

### Fixed
- Mac app 0.2: macOS showed two media controls for the same song. There is now one, with previous, pause and next.

## 2026-12-23 (v1.21.1)

### Fixed
- No song played in the Mac app or Safari when the web server sends a strict `Referrer-Policy` header (YouTube error 153).
- When YouTube refuses the whole page (error 153), Musca now stops with a message instead of flagging every song as unplayable.
- The favourites list in Settings › History was missing its top divider.

## 2026-12-23 (v1.21.0)

### New
- **Mac app:** a native window for your Musca site, with media keys, Control Centre and playback with the window closed. Source in `mac/`.
- **YouTube Music:** a YouTube account can be connected from the Mac app.

### Fixed
- The volume slider's track was almost invisible in Safari.

## 2026-12-22

### New
- **Docker:** image `ghcr.io/lemvpt/musca` (amd64 and arm64) and a `compose.yaml`, with data kept in a volume.
- **Favourites:**
  - a heart in the player and on the Now Playing screen;
  - a Favourites page with Play, Shuffle, sorting and 50/100 per page;
  - a Favourites tab in Settings › History, with CSV export.
- **Song menu (•••):** artist on YouTube or Bandcamp, add or remove favourite, ban artist.
- **YouTube Music:** playlists are sent to a connected YouTube account automatically, named "Musca #NN". Banned songs are removed there, and deleting a playlist deletes its copy.
- **Song details:** album, year and length on each song, with the total running time under the title.
- **Seeds:** click a seed to stop using that artist as a seed.
- **Blacklist:** entries are labelled Recommendation, Seed or Track, with a filter and "Unban all".
- **Playlist history:** admins can delete playlists. Playlist numbers are permanent and never reused.
- **Discovery:** no song is repeated across playlists, and studio versions are preferred over live ones.
- **Playlist menu:** the 10 newest playlists, plus a link to the archive.
- **Sign-in:** sessions last 14 days, with "remember me" for 60 days. Diagnostics shows both.
- **Logs:** errors from outside services, with buttons to clear them.
- **Design:** bigger cover and buttons on the phone Now Playing screen, and a new home icon.

### Fixed
- Playlists sent to YouTube arrived empty.
- Recent playlists had no song lengths.
- Switching playlists stopped the player from following what was playing.
- Switching playlists was slow.
- Sessions ended after about 24 minutes of inactivity.
- The seeds list left out seeds added during top-ups.

## 2026-12-05

- First release.
