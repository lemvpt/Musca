<?php
declare(strict_types=1);

namespace Musca;

use PDO;

final class SourceResolver
{
    private PDO $pdo;
    private SettingsRepo $settings;

    /**
     * Why the last resolvePlayable() returned null:
     *  'unplayable'    sources were found but none passed the playback check
     *  'not_found'     the source services answered but have no match for this track
     *  'service_error' a source service failed (no key, quota exceeded, network): not the track's fault
     */
    public string $lastFailure = '';
    private bool $serviceError = false;
    /** videoId => length in seconds, from the videos.list call made for the playability check. */
    private array $videoSeconds = [];

    public function __construct(PDO $pdo, SettingsRepo $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
    }

    public function resolveTrack(array $track): array
    {
        $artist = trim((string)($track['artist_name'] ?? ''));
        $title = trim((string)($track['title'] ?? ''));
        $existingSpotifyUri = trim((string)($track['spotify_uri'] ?? ''));
        $hintUrl = trim((string)($track['source_hint_url'] ?? ''));

        if ($artist === '' || $title === '') {
            return $this->fallbackExternal($artist, $title, $existingSpotifyUri);
        }

        // 1. Try YouTube Music via optional ytmusicapi companion bridge (if configured)
        $bridgeUrl = rtrim($this->settings->get('ytmusic_bridge_url'), '/');
        if ($bridgeUrl !== '') {
            $ytm = $this->searchViaYtMusicBridge($bridgeUrl, $artist, $title);
            if ($ytm !== null) {
                return [
                    'source_type' => 'ytmusic',
                    'source_id' => $ytm['videoId'],
                    'source_url' => 'https://music.youtube.com/watch?v=' . rawurlencode($ytm['videoId']),
                    'spotify_uri' => $existingSpotifyUri ?: null,
                    'artwork_url' => $ytm['artwork_url'] ?? ($track['artwork_url'] ?? null),
                ];
            }
        }

        // 2. Try YouTube Data API v3: prioritize YouTube Music "- Topic" Art Tracks, then standard YouTube
        $ytApiKey = $this->settings->get('youtube_api_key');
        if ($ytApiKey !== '') {
            $ytMatch = $this->searchYouTubeDataApi($ytApiKey, $artist, $title);
            if ($ytMatch !== null) {
                return [
                    'source_type' => $ytMatch['source_type'], // 'ytmusic' or 'youtube'
                    'source_id' => $ytMatch['videoId'],
                    'source_url' => $ytMatch['source_type'] === 'ytmusic'
                        ? 'https://music.youtube.com/watch?v=' . rawurlencode($ytMatch['videoId'])
                        : 'https://www.youtube.com/watch?v=' . rawurlencode($ytMatch['videoId']),
                    'spotify_uri' => $existingSpotifyUri ?: null,
                    'artwork_url' => $ytMatch['artwork_url'] ?? ($track['artwork_url'] ?? null),
                ];
            }
        }

        // 3. Fallback to Spotify Embed playback (no Spotify account or API key required)
        if ($existingSpotifyUri !== '' && preg_match('/^spotify:track:([A-Za-z0-9]+)$/', $existingSpotifyUri, $m)) {
            return [
                'source_type' => 'spotify',
                'source_id' => $m[1],
                'source_url' => 'https://open.spotify.com/track/' . $m[1],
                'spotify_uri' => $existingSpotifyUri,
                'artwork_url' => $track['artwork_url'] ?? null,
            ];
        }

        $spotifyFallback = $this->resolveSpotifyViaOpenBridge($artist, $title, $hintUrl);
        if ($spotifyFallback !== null) {
            return [
                'source_type' => 'spotify',
                'source_id' => $spotifyFallback['id'],
                'source_url' => 'https://open.spotify.com/track/' . $spotifyFallback['id'],
                'spotify_uri' => 'spotify:track:' . $spotifyFallback['id'],
                'artwork_url' => $spotifyFallback['artwork_url'] ?? ($track['artwork_url'] ?? null),
            ];
        }

        return $this->fallbackExternal($artist, $title, $existingSpotifyUri);
    }

    public function resolveAndSavePlaylistTrack(int $playlistTrackId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM playlist_tracks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $playlistTrackId]);
        $track = $stmt->fetch();
        if (!$track) {
            return null;
        }

        $resolved = $this->resolvePlayable($track)
            ?? $this->fallbackExternal((string)$track['artist_name'], (string)$track['title'], (string)($track['spotify_uri'] ?? ''));
        $now = gmdate('c');
        if ((int)($track['duration_sec'] ?? 0) <= 0) {
            $secs = (int)($resolved['duration_sec'] ?? 0) ?: $this->lookupSeconds((string)$track['artist_name'], (string)$track['title']);
            if ($secs > 0) {
                $this->pdo->prepare('UPDATE playlist_tracks SET duration_sec = :d WHERE id = :id')->execute([':d' => $secs, ':id' => $playlistTrackId]);
                $resolved['duration_sec'] = $secs;
            }
        } else {
            unset($resolved['duration_sec']);
        }

        $this->pdo->prepare(
            'UPDATE playlist_tracks
             SET source_type = :st, source_id = :sid, source_url = :surl, spotify_uri = :sp, artwork_url = :art, alt_sources = :alt, resolved_at = :res
             WHERE id = :id'
        )->execute([
            ':alt' => !empty($resolved['alt_sources']) ? json_encode($resolved['alt_sources'], JSON_UNESCAPED_SLASHES) : null,
            ':st' => $resolved['source_type'],
            ':sid' => $resolved['source_id'],
            ':surl' => $resolved['source_url'],
            ':sp' => $resolved['spotify_uri'],
            ':art' => $resolved['artwork_url'],
            ':res' => $now,
            ':id' => $playlistTrackId,
        ]);

        $resolved['alt_sources'] = !empty($resolved['alt_sources']) ? json_encode($resolved['alt_sources'], JSON_UNESCAPED_SLASHES) : null;
        return array_merge($track, $resolved, ['resolved_at' => $now]);
    }

    private function searchViaYtMusicBridge(string $bridgeUrl, string $artist, string $title): ?array
    {
        $token = $this->settings->get('ytmusic_bridge_token');
        $cookie = $this->settings->get('ytmusic_cookie');
        $headers = [];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $res = HttpClient::postJson($bridgeUrl . '/search', [
            'query' => $artist . ' ' . $title,
            'artist' => $artist,
            'title' => $title,
            'cookie' => $cookie !== '' ? $cookie : null,
        ], $headers, 10);

        if ($res['status'] === 200 && !empty($res['json']['videoId'])) {
            return [
                'videoId' => (string)$res['json']['videoId'],
                'artwork_url' => $res['json']['thumbnail'] ?? null,
            ];
        }
        return null;
    }

    /**
     * Ranked YouTube candidates: "- Topic" Art Tracks (YouTube Music) first, then regular videos.
     */
    private function searchYouTubeCandidates(string $apiKey, string $artist, string $title): array
    {
        $params = [
            'part' => 'snippet',
            'q' => $artist . ' - ' . $title,
            'type' => 'video',
            'videoCategoryId' => '10',
            'videoEmbeddable' => 'true',
            'videoSyndicated' => 'true',
            'maxResults' => 6,
            'key' => $apiKey,
        ];

        $res = HttpClient::getJson('https://www.googleapis.com/youtube/v3/search?' . http_build_query($params), [], 10);
        if ($res['status'] !== 200) {
            $this->serviceError = true;
            return [];
        }
        if (empty($res['json']['items'])) {
            return [];
        }

        $topic = [];
        $other = [];
        foreach ($res['json']['items'] as $item) {
            $videoId = $item['id']['videoId'] ?? '';
            if ($videoId === '') {
                continue;
            }
            $snippet = $item['snippet'] ?? [];
            $channel = (string)($snippet['channelTitle'] ?? '');
            $desc = (string)($snippet['description'] ?? '');
            $thumb = $snippet['thumbnails']['high']['url']
                ?? ($snippet['thumbnails']['medium']['url'] ?? ($snippet['thumbnails']['default']['url'] ?? null));

            $isTopic = str_ends_with($channel, '- Topic')
                || stripos($desc, 'Provided to YouTube by') !== false
                || stripos($desc, 'Auto-generated by YouTube') !== false;

            $entry = [
                'source_type' => $isTopic ? 'ytmusic' : 'youtube',
                'videoId' => $videoId,
                'artwork_url' => $thumb,
            ];
            if ($isTopic) {
                $topic[] = $entry;
            } else {
                $other[] = $entry;
            }
        }

        return array_merge($topic, $other);
    }

    private function searchYouTubeDataApi(string $apiKey, string $artist, string $title): ?array
    {
        $list = $this->searchYouTubeCandidates($apiKey, $artist, $title);
        return $list[0] ?? null;
    }

    /**
     * Resolves a source that is verified to play in the embedded players.
     * Walks every candidate (YT Music bridge, YouTube results, Spotify) and returns the first
     * one that passes the playback check, or null when nothing playable exists.
     */
    public function resolvePlayable(array $track): ?array
    {
        $artist = trim((string)($track['artist_name'] ?? ''));
        $title = trim((string)($track['title'] ?? ''));
        $existingSpotifyUri = trim((string)($track['spotify_uri'] ?? ''));
        $hintUrl = trim((string)($track['source_hint_url'] ?? ''));
        $this->lastFailure = 'not_found';
        $this->serviceError = false;
        if ($artist === '' || $title === '') {
            return null;
        }

        $ytCandidates = [];
        $foundAny = false;
        $bridgeUrl = rtrim($this->settings->get('ytmusic_bridge_url'), '/');
        if ($bridgeUrl !== '') {
            $ytm = $this->searchViaYtMusicBridge($bridgeUrl, $artist, $title);
            if ($ytm !== null) {
                $ytCandidates[] = ['source_type' => 'ytmusic', 'videoId' => $ytm['videoId'], 'artwork_url' => $ytm['artwork_url'] ?? null];
            }
        }
        $ytApiKey = $this->settings->get('youtube_api_key');
        if ($ytApiKey !== '') {
            foreach ($this->searchYouTubeCandidates($ytApiKey, $artist, $title) as $c) {
                $ytCandidates[] = $c;
            }
        }

        if ($ytCandidates) {
            $foundAny = true;
            $ids = array_values(array_unique(array_map(static fn(array $c): string => $c['videoId'], $ytCandidates)));
            $status = $ytApiKey !== '' ? $this->fetchYouTubeStatus($ytApiKey, $ids) : [];
            $checked = 0;
            $seen = [];
            foreach ($ytCandidates as $i => $c) {
                if ($checked >= 4) {
                    break;
                }
                $vid = $c['videoId'];
                if (isset($seen[$vid]) || (isset($status[$vid]) && $status[$vid] !== true)) {
                    continue; // duplicate, or blocked by API metadata (not embeddable, private, age restricted...)
                }
                $seen[$vid] = true;
                $checked++;
                if (!$this->youtubeEmbedWorks($vid)) {
                    continue;
                }
                // Other results from the same search (no extra quota): the browser playback test
                // falls back to these when the label blocks embedded playback of the first one.
                $alternates = [];
                foreach (array_slice($ytCandidates, $i + 1) as $alt) {
                    $aid = $alt['videoId'];
                    if ($aid === $vid || isset($seen[$aid]) || (isset($status[$aid]) && $status[$aid] !== true)) {
                        continue;
                    }
                    $seen[$aid] = true;
                    $alternates[] = ['t' => $alt['source_type'], 'id' => $aid, 'art' => $alt['artwork_url'] ?? null];
                    if (count($alternates) >= 5) {
                        break;
                    }
                }
                return [
                    // The length of the video that will actually play.
                    'duration_sec' => $this->videoSeconds[$vid] ?? 0,
                    'source_type' => $c['source_type'],
                    'source_id' => $vid,
                    'source_url' => self::youtubeUrl($c['source_type'], $vid),
                    'spotify_uri' => $existingSpotifyUri ?: null,
                    'artwork_url' => $c['artwork_url'] ?? ($track['artwork_url'] ?? null),
                    'alt_sources' => $alternates,
                ];
            }
        }

        // Spotify Embed fallback (no account required)
        $spotifyId = null;
        $artwork = $track['artwork_url'] ?? null;
        if ($existingSpotifyUri !== '' && preg_match('/^spotify:track:([A-Za-z0-9]+)$/', $existingSpotifyUri, $m)) {
            $spotifyId = $m[1];
        } else {
            $sp = $this->resolveSpotifyViaOpenBridge($artist, $title, $hintUrl);
            if ($sp !== null) {
                $spotifyId = $sp['id'];
                $artwork = $artwork ?: ($sp['artwork_url'] ?? null);
            }
        }
        if ($spotifyId !== null) {
            $foundAny = true;
        }
        if ($spotifyId !== null && $this->spotifyEmbedWorks($spotifyId)) {
            return [
                'source_type' => 'spotify',
                'source_id' => $spotifyId,
                'source_url' => 'https://open.spotify.com/track/' . $spotifyId,
                'spotify_uri' => 'spotify:track:' . $spotifyId,
                'artwork_url' => $artwork,
            ];
        }

        if ($foundAny) {
            $this->lastFailure = 'unplayable';
        } elseif ($this->serviceError || !$this->hasPlayableSourceConfigured()) {
            $this->lastFailure = 'service_error';
        }
        return null;
    }

    /** "PT3M45S" => 225. */
    public static function isoSeconds(string $iso): int
    {
        if (!preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m)) {
            return 0;
        }
        return (int)($m[1] ?? 0) * 86400 + (int)($m[2] ?? 0) * 3600 + (int)($m[3] ?? 0) * 60 + (int)($m[4] ?? 0);
    }

    /** A track's length from Deezer's catalogue (no key needed), 0 when unknown. */
    public function lookupSeconds(string $artist, string $title): int
    {
        if (trim($artist) === '' || trim($title) === '') {
            return 0;
        }
        $q = 'artist:"' . str_replace('"', '', $artist) . '" track:"' . str_replace('"', '', $title) . '"';
        $res = HttpClient::getJson('https://api.deezer.com/search/track?' . http_build_query(['q' => $q, 'limit' => 1]), [], 8);
        return (int)($res['json']['data'][0]['duration'] ?? 0);
    }

    /**
     * Fills in missing lengths of tracks already in playlists: YouTube's videos.list for 50 tracks
     * at a time (1 quota unit), then Deezer. Works through track ids in order, so a track no
     * source knows is only asked about once. Returns how many tracks got a length.
     */
    public function backfillDurations(int $budgetSec = 8): int
    {
        $from = (int)$this->settings->get('duration_backfill_upto', '0');
        $rows = $this->pdo->prepare(
            'SELECT id, artist_name, title, source_type, source_id FROM playlist_tracks
             WHERE duration_sec <= 0 AND id > :from ORDER BY id LIMIT 200'
        );
        $rows->execute([':from' => $from]);
        $rows = $rows->fetchAll();
        if (!$rows) {
            return 0;
        }
        $start = time();
        $found = [];
        $apiKey = $this->settings->get('youtube_api_key');
        if ($apiKey !== '') {
            $byVid = [];
            foreach ($rows as $r) {
                if (in_array($r['source_type'], ['youtube', 'ytmusic'], true) && preg_match('/^[A-Za-z0-9_-]{11}$/', (string)$r['source_id'])) {
                    $byVid[(string)$r['source_id']][] = (int)$r['id'];
                }
            }
            foreach (array_chunk(array_keys($byVid), 50) as $chunk) {
                $res = HttpClient::getJson('https://www.googleapis.com/youtube/v3/videos?' . http_build_query([
                    'part' => 'contentDetails', 'id' => implode(',', $chunk), 'key' => $apiKey,
                ]), [], 10);
                foreach ($res['json']['items'] ?? [] as $v) {
                    $secs = self::isoSeconds((string)($v['contentDetails']['duration'] ?? ''));
                    foreach ($byVid[(string)($v['id'] ?? '')] ?? [] as $tid) {
                        if ($secs > 0) {
                            $found[$tid] = $secs;
                        }
                    }
                }
            }
        }
        $upto = $from;
        $upd = $this->pdo->prepare('UPDATE playlist_tracks SET duration_sec = :d WHERE id = :id');
        foreach ($rows as $r) {
            $tid = (int)$r['id'];
            if (!isset($found[$tid])) {
                if (time() - $start >= $budgetSec) {
                    break; // the rest next time
                }
                $secs = $this->lookupSeconds((string)$r['artist_name'], (string)$r['title']);
                if ($secs > 0) {
                    $found[$tid] = $secs;
                }
            }
            if (isset($found[$tid])) {
                $upd->execute([':d' => $found[$tid], ':id' => $tid]);
            }
            $upto = $tid;
        }
        $this->settings->set('duration_backfill_upto', (string)$upto);
        return count(array_filter(array_keys($found), static fn(int $t): bool => $t <= $upto));
    }

    public static function youtubeUrl(string $type, string $videoId): string
    {
        return $type === 'ytmusic'
            ? 'https://music.youtube.com/watch?v=' . rawurlencode($videoId)
            : 'https://www.youtube.com/watch?v=' . rawurlencode($videoId);
    }

    /** True when at least one source that can return embeddable media is configured. */
    public function hasPlayableSourceConfigured(): bool
    {
        return $this->settings->get('youtube_api_key') !== '' || $this->settings->get('ytmusic_bridge_url') !== '';
    }

    /**
     * videos.list (1 quota unit for the whole batch). Maps videoId => true when playable in an embed,
     * or a short reason string when YouTube reports it would fail.
     */
    private function fetchYouTubeStatus(string $apiKey, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $res = HttpClient::getJson('https://www.googleapis.com/youtube/v3/videos?' . http_build_query([
            'part' => 'status,contentDetails',
            'id' => implode(',', array_slice($ids, 0, 50)),
            'key' => $apiKey,
        ]), [], 10);
        if ($res['status'] !== 200 || !isset($res['json']['items'])) {
            return []; // unknown: rely on the oEmbed check
        }

        $out = array_fill_keys($ids, 'unavailable');
        $region = strtoupper(trim((string)$this->settings->get('playback_region', '')));
        foreach ($res['json']['items'] as $v) {
            $id = (string)($v['id'] ?? '');
            $st = $v['status'] ?? [];
            $cd = $v['contentDetails'] ?? [];
            $secs = self::isoSeconds((string)($cd['duration'] ?? ''));
            if ($secs > 0) {
                $this->videoSeconds[$id] = $secs;
            }
            if (($st['embeddable'] ?? true) === false) {
                $out[$id] = 'not embeddable';
            } elseif (($st['privacyStatus'] ?? 'public') === 'private') {
                $out[$id] = 'private';
            } elseif (!in_array(($st['uploadStatus'] ?? 'processed'), ['processed', 'uploaded'], true)) {
                $out[$id] = 'not processed';
            } elseif (($cd['contentRating']['ytRating'] ?? '') === 'ytAgeRestricted') {
                $out[$id] = 'age restricted';
            } elseif ($region !== '' && (
                in_array($region, $cd['regionRestriction']['blocked'] ?? [], true)
                || (isset($cd['regionRestriction']['allowed']) && !in_array($region, $cd['regionRestriction']['allowed'], true))
            )) {
                $out[$id] = 'region blocked';
            } else {
                $out[$id] = true;
            }
        }
        return $out;
    }

    /** oEmbed answers 401/403 for videos whose owner disabled embedding, 404 for removed videos. */
    private function youtubeEmbedWorks(string $videoId): bool
    {
        $res = HttpClient::getJson('https://www.youtube.com/oembed?' . http_build_query([
            'url' => 'https://www.youtube.com/watch?v=' . $videoId,
            'format' => 'json',
        ]), [], 8);
        if ($res['status'] === 200) {
            return !empty($res['json']['html']);
        }
        // 400/401/403/404: removed, private or embedding disabled. Anything else (network, 5xx) is
        // inconclusive, so trust the videos.list metadata rather than drop a good track.
        return !in_array($res['status'], [400, 401, 403, 404], true);
    }

    private function spotifyEmbedWorks(string $trackId): bool
    {
        $res = HttpClient::getJson('https://open.spotify.com/oembed?' . http_build_query([
            'url' => 'https://open.spotify.com/track/' . $trackId,
        ]), [], 8);
        return $res['status'] === 200 && !empty($res['json']['html']);
    }

    /**
     * Resolves a Spotify track ID for embed playback without any Spotify account or API credentials,
     * using Deezer's open track lookup + Odesli (song.link) public cross-platform link resolver.
     */
    private function resolveSpotifyViaOpenBridge(string $artist, string $title, string $hintUrl = ''): ?array
    {
        $lookupUrl = $hintUrl;
        $artwork = null;

        if ($lookupUrl === '') {
            $q = 'artist:"' . str_replace('"', '', $artist) . '" track:"' . str_replace('"', '', $title) . '"';
            $dz = HttpClient::getJson('https://api.deezer.com/search?' . http_build_query(['q' => $q, 'limit' => 1]), [], 8);
            $item = $dz['json']['data'][0] ?? null;
            if (!empty($item['link'])) {
                $lookupUrl = (string)$item['link'];
                $artwork = $item['album']['cover_big'] ?? ($item['album']['cover_medium'] ?? null);
            }
        }

        if ($lookupUrl === '') {
            return null;
        }

        $odesli = HttpClient::getJson(
            'https://api.song.link/v1-alpha.1/links?' . http_build_query(['url' => $lookupUrl]),
            [],
            8
        );

        $spUrl = (string)($odesli['json']['linksByPlatform']['spotify']['url'] ?? '');
        if ($spUrl !== '' && preg_match('#/track/([A-Za-z0-9]+)#', $spUrl, $m)) {
            return [
                'id' => $m[1],
                'artwork_url' => $artwork,
            ];
        }

        return null;
    }

    private function fallbackExternal(string $artist, string $title, string $existingSpotifyUri): array
    {
        $q = rawurlencode(trim($artist . ' ' . $title));
        return [
            'source_type' => 'external',
            'source_id' => null,
            'source_url' => 'https://music.youtube.com/search?q=' . $q,
            'spotify_uri' => $existingSpotifyUri ?: null,
            'artwork_url' => null,
        ];
    }
}
