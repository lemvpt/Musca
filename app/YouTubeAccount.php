<?php
declare(strict_types=1);

namespace Musca;

use PDO;

/**
 * Connects one YouTube account through Google sign-in (OAuth) and copies Musca playlists into it,
 * so they can be played in the YouTube Music app (with background play for Premium accounts).
 */
final class YouTubeAccount
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    private const API = 'https://www.googleapis.com/youtube/v3';
    private const SCOPE = 'https://www.googleapis.com/auth/youtube';

    private PDO $pdo;
    private SettingsRepo $settings;
    private ?string $accessToken = null;

    public function __construct(PDO $pdo, SettingsRepo $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
        // Playlists sent before the empty-playlist fix were marked "sent" with no songs on YouTube:
        // clear the mark once so they are filled in (songs already there are never added twice).
        if ($this->settings->get('youtube_sync_fix') !== '1') {
            $this->pdo->exec('UPDATE playlists SET yt_synced_at = NULL WHERE yt_playlist_id IS NOT NULL');
            $this->settings->set('youtube_sync_fix', '1');
        }
    }

    public static function redirectUri(): string
    {
        return App::baseUrl() . '/api/youtube.php?action=callback';
    }

    public function hasClient(): bool
    {
        return $this->settings->get('youtube_oauth_client_id') !== ''
            && $this->settings->get('youtube_oauth_client_secret') !== '';
    }

    public function isConnected(): bool
    {
        return $this->settings->get('youtube_refresh_token') !== '';
    }

    public function exportEnabled(): bool
    {
        return $this->settings->get('youtube_export_enabled') === '1' && $this->isConnected();
    }

    /** Playlists created from this moment on are sent automatically. */
    public function exportSince(): string
    {
        $since = $this->settings->get('youtube_export_since');
        if ($since === '' && $this->exportEnabled()) {
            $since = gmdate('c');
            $this->settings->set('youtube_export_since', $since);
        }
        return $since;
    }

    public function status(): array
    {
        return [
            'has_client' => $this->hasClient(),
            'connected' => $this->isConnected(),
            'channel' => $this->settings->get('youtube_channel_title'),
            'error' => $this->settings->get('youtube_oauth_error'),
            'export_enabled' => $this->exportEnabled(),
            'redirect_uri' => self::redirectUri(),
        ];
    }

    public function authUrl(string $state): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $this->settings->get('youtube_oauth_client_id'),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent', // always hand out a refresh token
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    /** Swaps Google's one-time code for tokens and remembers the account. */
    public function finishConnect(string $code): array
    {
        $res = HttpClient::postForm(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => $this->settings->get('youtube_oauth_client_id'),
            'client_secret' => $this->settings->get('youtube_oauth_client_secret'),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        $json = $res['json'] ?? [];
        if (empty($json['refresh_token'])) {
            $why = (string)($json['error_description'] ?? $json['error'] ?? $res['error'] ?? 'no refresh token returned');
            return ['ok' => false, 'error' => 'Google sign-in failed: ' . $why];
        }
        $this->settings->set('youtube_refresh_token', (string)$json['refresh_token']);
        $this->settings->set('youtube_oauth_error', '');
        $this->accessToken = (string)($json['access_token'] ?? '');

        $ch = $this->call('GET', '/channels?' . http_build_query(['part' => 'snippet', 'mine' => 'true']));
        $title = $ch['ok'] ? (string)($ch['data']['items'][0]['snippet']['title'] ?? '') : '';
        $this->settings->set('youtube_channel_title', $title !== '' ? $title : 'YouTube account');
        return ['ok' => true, 'channel' => $title];
    }

    public function disconnect(): void
    {
        $token = $this->settings->get('youtube_refresh_token');
        if ($token !== '') {
            HttpClient::postForm(self::REVOKE_URL, ['token' => $token], [], 10);
        }
        $this->settings->set('youtube_refresh_token', '');
        $this->settings->set('youtube_channel_title', '');
        $this->settings->set('youtube_oauth_error', '');
        $this->pdo->exec('UPDATE playlists SET yt_playlist_id = NULL, yt_synced_at = NULL');
    }

    /**
     * 'send': copies a playlist to YouTube once. A playlist that was sent completely is never
     * sent again; an unfinished send carries on. 'prune': only removes tracks that were
     * blacklisted since, from a playlist already on YouTube.
     * Stops after $budget seconds; the caller repeats while 'done' is false.
     */
    public function syncPlaylist(array $playlist, int $budget = 60, string $mode = 'send'): array
    {
        if (!$this->isConnected()) {
            return ['ok' => false, 'error' => 'Connect a YouTube account in Settings › Services › Youtube first.'];
        }
        $start = time();
        $pid = (int)$playlist['id'];
        $prune = $mode === 'prune';
        if ($prune && (string)($playlist['yt_playlist_id'] ?? '') === '') {
            return ['ok' => true, 'done' => true, 'yt_playlist_id' => '', 'added' => 0, 'removed' => 0];
        }
        if (!$prune && (string)($playlist['yt_synced_at'] ?? '') !== '') {
            return ['ok' => true, 'done' => true, 'already' => true, 'yt_playlist_id' => (string)$playlist['yt_playlist_id'], 'added' => 0, 'removed' => 0];
        }
        // One sender at a time, so two open tabs can't create two YouTube playlists.
        $claim = $this->pdo->prepare('UPDATE playlists SET yt_lock = :now WHERE id = :id AND (yt_lock IS NULL OR yt_lock < :stale)');
        $claim->execute([':now' => time(), ':id' => $pid, ':stale' => time() - 150]);
        if ($claim->rowCount() === 0) {
            return ['ok' => true, 'done' => false, 'busy' => true, 'yt_playlist_id' => (string)($playlist['yt_playlist_id'] ?? ''), 'added' => 0, 'removed' => 0];
        }
        try {
            // Re-read under the lock: another tab may have just finished.
            $row = $this->pdo->prepare('SELECT yt_playlist_id, yt_synced_at FROM playlists WHERE id = :id');
            $row->execute([':id' => $pid]);
            $cur = $row->fetch() ?: [];
            $playlist['yt_playlist_id'] = $cur['yt_playlist_id'] ?? null;
            if (!$prune && (string)($cur['yt_synced_at'] ?? '') !== '') {
                return ['ok' => true, 'done' => true, 'already' => true, 'yt_playlist_id' => (string)$cur['yt_playlist_id'], 'added' => 0, 'removed' => 0];
            }
            return $this->runSync($playlist, $start, $budget, $prune);
        } finally {
            $this->pdo->prepare('UPDATE playlists SET yt_lock = NULL WHERE id = :id')->execute([':id' => $pid]);
        }
    }

    private function runSync(array $playlist, int $start, int $budget, bool $prune): array
    {
        $pid = (int)$playlist['id'];

        $want = [];
        foreach ($playlist['tracks'] ?? [] as $t) {
            $isYt = in_array((string)($t['source_type'] ?? ''), ['youtube', 'ytmusic'], true);
            $vid = (string)($t['source_id'] ?? '');
            if (($t['play_state'] ?? '') === 'ok' && $isYt && preg_match('/^[A-Za-z0-9_-]{11}$/', $vid) && !isset($want[$vid])) {
                $want[$vid] = true;
            }
        }

        $ytId = (string)($playlist['yt_playlist_id'] ?? '');
        $have = [];
        if ($ytId !== '') {
            $items = $this->listItems($ytId);
            if ($items === null) {
                if ($prune) {
                    return ['ok' => true, 'done' => true, 'yt_playlist_id' => $ytId, 'added' => 0, 'removed' => 0];
                }
                $ytId = ''; // deleted on YouTube before the first send finished: make a new one
            } elseif (isset($items['error'])) {
                return ['ok' => false, 'error' => $items['error']];
            } else {
                $have = $items;
            }
        }
        if ($ytId === '') {
            if (!$want) {
                return ['ok' => false, 'error' => 'This playlist has no YouTube tracks to send.'];
            }
            $created = $this->call('POST', '/playlists?part=snippet,status', [
                'snippet' => self::titleFor($playlist),
                'status' => ['privacyStatus' => $this->settings->get('youtube_export_privacy', 'private') === 'unlisted' ? 'unlisted' : 'private'],
            ]);
            if (!$created['ok']) {
                return $created;
            }
            $ytId = (string)$created['data']['id'];
            $this->pdo->prepare('UPDATE playlists SET yt_playlist_id = :y WHERE id = :id')->execute([':y' => $ytId, ':id' => $pid]);
        }

        $added = 0;
        $removed = 0;
        $skipped = 0;
        $skipReason = '';
        $done = true;
        foreach ($have as $vid => $itemId) {
            if (isset($want[$vid])) {
                continue;
            }
            if (time() - $start >= $budget) { $done = false; break; }
            $del = $this->call('DELETE', '/playlistItems?' . http_build_query(['id' => $itemId]));
            if (!$del['ok']) {
                return $del + ['yt_playlist_id' => $ytId];
            }
            $removed++;
        }
        if ($done && !$prune) {
            foreach (array_keys($want) as $vid) {
                if (isset($have[$vid])) {
                    continue;
                }
                if (time() - $start >= $budget) { $done = false; break; }
                $ins = $this->insertItem($ytId, $vid);
                if (!$ins['ok']) {
                    // A single video YouTube won't take (removed, private, blocked) shouldn't stop the rest.
                    if (in_array($ins['reason'] ?? '', self::VIDEO_REASONS, true)) {
                        $skipped++;
                        $skipReason = $skipReason !== '' ? $skipReason : (string)$ins['error'];
                        ServiceLog::record(self::API . '/playlistItems', (int)($ins['status'] ?? 0), "Song {$vid} not added: " . $ins['error'], null);
                        continue;
                    }
                    return $ins + ['yt_playlist_id' => $ytId, 'added' => $added];
                }
                $added++;
            }
        }
        if ($done && !$prune && $want && $added === 0 && !array_intersect_key($want, $have)) {
            // Nothing landed: leave it unsent so it is tried again, and say why.
            return ['ok' => false, 'yt_playlist_id' => $ytId, 'added' => 0,
                'error' => 'YouTube refused every song' . ($skipReason !== '' ? ': ' . preg_replace('/^YouTube:\s*/', '', $skipReason) : '.')];
        }
        if ($done && !$prune) {
            $this->pdo->prepare('UPDATE playlists SET yt_synced_at = :t WHERE id = :id')->execute([':t' => gmdate('c'), ':id' => $pid]);
        }
        return ['ok' => true, 'done' => $done, 'yt_playlist_id' => $ytId, 'added' => $added, 'removed' => $removed, 'skipped' => $skipped];
    }

    public static function titleFor(array $playlist): array
    {
        return [
            'title' => sprintf('Musca #%02d', (int)($playlist['history_index'] ?? $playlist['id'] ?? 0)),
            'description' => 'Daily discovery playlist made by Musca: ' . mb_substr((string)($playlist['title'] ?? ''), 0, 200),
        ];
    }

    /** Gives every playlist already on YouTube its current name ("Musca #03"). */
    public function renameAll(): array
    {
        if (!$this->isConnected()) {
            return ['ok' => false, 'error' => 'Connect a YouTube account first.'];
        }
        $rows = $this->pdo->query('SELECT id, number AS history_index, title, yt_playlist_id FROM playlists WHERE yt_playlist_id IS NOT NULL AND yt_playlist_id <> \'\' ORDER BY id')->fetchAll();
        $renamed = 0;
        $missing = 0;
        foreach ($rows as $r) {
            $res = $this->call('PUT', '/playlists?part=snippet', [
                'id' => (string)$r['yt_playlist_id'],
                'snippet' => self::titleFor($r),
            ]);
            if ($res['ok']) {
                $renamed++;
            } elseif (($res['status'] ?? 0) === 404) {
                $missing++; // deleted on YouTube
            } else {
                return $res + ['renamed' => $renamed];
            }
        }
        return ['ok' => true, 'renamed' => $renamed, 'missing' => $missing];
    }

    /** Deletes a playlist's copy on YouTube. One already gone there counts as deleted. */
    public function deleteRemote(string $ytId): array
    {
        if ($ytId === '') {
            return ['ok' => true, 'deleted' => false];
        }
        if (!$this->isConnected()) {
            return ['ok' => false, 'error' => 'YouTube is not connected, so its copy was kept.'];
        }
        $res = $this->call('DELETE', '/playlists?id=' . rawurlencode($ytId));
        if ($res['ok']) {
            return ['ok' => true, 'deleted' => true];
        }
        if (($res['status'] ?? 0) === 404) {
            return ['ok' => true, 'deleted' => false];
        }
        return $res;
    }

    /** Reasons that mean "this one video can't go in a playlist", not a problem with the playlist. */
    private const VIDEO_REASONS = ['videoNotFound', 'forbidden', 'invalidResourceId', 'videoNotAvailable'];

    /**
     * Adds one video. A playlist created a moment ago can answer "playlist not found" for a few
     * seconds, and YouTube sometimes answers 409 / 5xx under load: those are retried.
     */
    private function insertItem(string $ytId, string $vid): array
    {
        $res = ['ok' => false, 'error' => 'YouTube: could not add the song'];
        for ($try = 0; $try < 4; $try++) {
            if ($try > 0) {
                sleep(2 * $try);
            }
            $res = $this->call('POST', '/playlistItems?part=snippet', [
                'snippet' => ['playlistId' => $ytId, 'resourceId' => ['kind' => 'youtube#video', 'videoId' => $vid]],
            ]);
            if ($res['ok']) {
                return $res;
            }
            $st = (int)($res['status'] ?? 0);
            $retry = ($res['reason'] ?? '') === 'playlistNotFound' || $st === 409 || $st >= 500;
            if (!$retry) {
                break;
            }
        }
        return $res;
    }

    /** videoId => playlist item id, null if the playlist no longer exists, or ['error' => ...]. */
    private function listItems(string $ytId): ?array
    {
        $out = [];
        $page = '';
        for ($i = 0; $i < 10; $i++) {
            $q = ['part' => 'contentDetails', 'playlistId' => $ytId, 'maxResults' => 50];
            if ($page !== '') {
                $q['pageToken'] = $page;
            }
            $res = $this->call('GET', '/playlistItems?' . http_build_query($q));
            if (!$res['ok']) {
                return ($res['status'] ?? 0) === 404 ? null : ['error' => $res['error']];
            }
            foreach ($res['data']['items'] ?? [] as $it) {
                $vid = (string)($it['contentDetails']['videoId'] ?? '');
                if ($vid !== '') {
                    $out[$vid] = (string)$it['id'];
                }
            }
            $page = (string)($res['data']['nextPageToken'] ?? '');
            if ($page === '') {
                break;
            }
        }
        return $out;
    }

    private function token(): ?string
    {
        if ($this->accessToken !== null && $this->accessToken !== '') {
            return $this->accessToken;
        }
        $res = HttpClient::postForm(self::TOKEN_URL, [
            'client_id' => $this->settings->get('youtube_oauth_client_id'),
            'client_secret' => $this->settings->get('youtube_oauth_client_secret'),
            'refresh_token' => $this->settings->get('youtube_refresh_token'),
            'grant_type' => 'refresh_token',
        ]);
        $token = (string)($res['json']['access_token'] ?? '');
        if ($token === '') {
            if (($res['json']['error'] ?? '') === 'invalid_grant') {
                // Revoked, or expired (Google ends sign-ins after 7 days while the app is in "Testing").
                $this->settings->set('youtube_oauth_error', 'The YouTube sign-in expired. Connect the account again.');
            }
            return null;
        }
        $this->accessToken = $token;
        return $token;
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        $token = $this->token();
        if ($token === null) {
            $why = $this->settings->get('youtube_oauth_error');
            return ['ok' => false, 'status' => 401, 'error' => $why !== '' ? $why : 'Could not sign in to YouTube. Check the OAuth client ID and secret.'];
        }
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        $json = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $res = HttpClient::request($method, self::API . $path, $headers, $json, 20);
        $status = (int)$res['status'];
        if ($res['error'] !== null) {
            return ['ok' => false, 'status' => 0, 'error' => 'Could not reach YouTube: ' . $res['error']];
        }
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'data' => $res['json'] ?? []];
        }
        $reason = (string)($res['json']['error']['errors'][0]['reason'] ?? '');
        $msg = (string)($res['json']['error']['message'] ?? "HTTP {$status}");
        if ($reason === 'quotaExceeded') {
            $msg = 'YouTube\'s daily API quota is used up. Sending continues tomorrow.';
        } elseif ($reason === 'youtubeSignupRequired') {
            $msg = 'This Google account has no YouTube channel yet. Create one on youtube.com first.';
        }
        return ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => 'YouTube: ' . strip_tags($msg)];
    }
}
