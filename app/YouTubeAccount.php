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
    private int $lock = 0;

    private const DESCRIPTION = 'Daily discovery playlist made by Musca';
    /** Seconds YouTube may take before a new playlist shows up everywhere. */
    private const SETTLE = 900;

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
     * 'send': copies a playlist to YouTube once. It first looks at what is on YouTube: a copy with
     * songs is kept (and completed if a send was cut short), an empty one is replaced, and a new
     * one is only made when there is none. 'prune': only removes tracks that were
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
        // One sender at a time, so two open tabs can't create two YouTube playlists.
        $claim = $this->pdo->prepare('UPDATE playlists SET yt_lock = :now WHERE id = :id AND (yt_lock IS NULL OR yt_lock < :stale)');
        $this->lock = time();
        $claim->execute([':now' => $this->lock, ':id' => $pid, ':stale' => time() - 150]);
        if ($claim->rowCount() === 0) {
            return ['ok' => true, 'done' => false, 'busy' => true, 'yt_playlist_id' => (string)($playlist['yt_playlist_id'] ?? ''), 'added' => 0, 'removed' => 0];
        }
        try {
            // Re-read under the lock: another tab may have just finished.
            $row = $this->pdo->prepare('SELECT yt_playlist_id, yt_synced_at, yt_create_at FROM playlists WHERE id = :id');
            $row->execute([':id' => $pid]);
            $playlist = array_merge($playlist, $row->fetch() ?: []);
            $row->closeCursor(); // left open, SQLite refuses our own writes if another page writes meanwhile
            return $this->runSync($playlist, $start, $budget, $prune);
        } finally {
            // Only our own claim: a sender that took over a stale one keeps it.
            $this->pdo->prepare('UPDATE playlists SET yt_lock = NULL WHERE id = :id AND yt_lock = :l')->execute([':id' => $pid, ':l' => $this->lock]);
        }
    }

    /** Renews the claim during a long send. False if another sender has taken over. */
    private function keepLock(int $pid): bool
    {
        $now = max(time(), $this->lock);
        $st = $this->pdo->prepare('UPDATE playlists SET yt_lock = :now WHERE id = :id AND yt_lock = :l');
        $st->execute([':now' => $now, ':id' => $pid, ':l' => $this->lock]);
        if ($now !== $this->lock && $st->rowCount() === 0) {
            return false;
        }
        $this->lock = $now;
        return true;
    }

    /** Every playlist on the account, or ['error' => ...]: an incomplete list is never returned as a full one. */
    public function listMine(): array
    {
        $out = [];
        $page = '';
        do {
            $q = ['part' => 'snippet,contentDetails', 'mine' => 'true', 'maxResults' => 50];
            if ($page !== '') {
                $q['pageToken'] = $page;
            }
            $res = $this->call('GET', '/playlists?' . http_build_query($q));
            if (!$res['ok'] || !isset($res['data']['items'])) {
                return ['error' => $res['error'] ?? 'YouTube: could not list the playlists on the account.'];
            }
            foreach ($res['data']['items'] as $it) {
                $out[(string)$it['id']] = [
                    'title' => (string)($it['snippet']['title'] ?? ''),
                    'made_by_musca' => str_starts_with((string)($it['snippet']['description'] ?? ''), self::DESCRIPTION),
                    'count' => (int)($it['contentDetails']['itemCount'] ?? -1), // -1: not told, so not known to be empty
                ];
            }
            $page = (string)($res['data']['nextPageToken'] ?? '');
        } while ($page !== '');
        return $out;
    }

    /**
     * Finds this playlist's copies on YouTube, by the saved id and by name (a copy whose id was never saved).
     * Returns ['use' => id or '', 'have' => its songs, 'empty' => ids to replace], or ['error' => ...].
     */
    private function findCopies(array $playlist): array
    {
        $mine = $this->listMine();
        if (isset($mine['error'])) {
            return $mine;
        }
        $linked = (string)($playlist['yt_playlist_id'] ?? '');
        $sinceCreate = time() - (int)($playlist['yt_create_at'] ?? 0);
        $title = self::titleFor($playlist)['title'];
        $ids = array_keys(array_filter($mine, static fn($p) => $p['made_by_musca'] && $p['title'] === $title));
        if ($linked !== '') {
            $ids = array_merge([$linked], array_values(array_diff($ids, [$linked])));
        }
        $best = '';
        $have = [];
        $empty = [];
        foreach ($ids as $id) {
            $id = (string)$id;
            $items = $this->listItems($id);
            if (isset($items['error'])) {
                return ['error' => $items['error']];
            }
            if ($items === null) {
                // YouTube can deny knowing a playlist for a while after making it. Only one that is
                // missing from the account too, and isn't new, was really deleted.
                if (isset($mine[$id]) || $sinceCreate < self::SETTLE) {
                    return ['error' => 'YouTube is still setting up this playlist. Try again in a few minutes.'];
                }
                continue;
            }
            if (!$items) {
                if (isset($mine[$id]) && $mine[$id]['count'] > 0) {
                    return ['error' => 'YouTube is still updating this playlist. Try again in a few minutes.'];
                }
                $empty[] = $id;
            } elseif ($best === '' || ($best !== $linked && count($items) > count($have))) {
                $best = $id;
                $have = $items;
            }
        }
        // An empty copy that an earlier try of this send made: fill it, so failed tries don't pile up.
        if ($best === '' && $empty && (int)($playlist['yt_create_at'] ?? 0) > 0) {
            if (in_array($linked, $empty, true)) {
                $best = $linked;
            } elseif ($linked === '') {
                $best = (string)end($empty); // made, but its id never reached us
            }
            $empty = array_values(array_diff($empty, [$best]));
        }
        return ['use' => $best, 'have' => $have, 'empty' => $empty];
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
        $synced = (string)($playlist['yt_synced_at'] ?? '') !== '';
        $empty = [];
        if ($prune) {
            $have = $this->listItems($ytId);
            if ($have === null) {
                return ['ok' => true, 'done' => true, 'yt_playlist_id' => $ytId, 'added' => 0, 'removed' => 0];
            }
            if (isset($have['error'])) {
                return ['ok' => false, 'error' => $have['error']];
            }
        } else {
            $found = $this->findCopies($playlist);
            if (isset($found['error'])) {
                return ['ok' => false, 'yt_playlist_id' => $ytId, 'error' => $found['error']];
            }
            // Sent before: done if its songs are there, and also if it was deleted on YouTube on purpose.
            if ($synced && ($found['use'] !== '' || !$found['empty'])) {
                return ['ok' => true, 'done' => true, 'already' => true, 'yt_playlist_id' => $ytId, 'added' => 0, 'removed' => 0];
            }
            if (!$want) {
                return ['ok' => false, 'error' => 'This playlist has no YouTube tracks to send.'];
            }
            $have = $found['have'];
            $empty = $found['empty'];
            if ($found['use'] === '') {
                // The last attempt may have made one without us hearing back: give it time to show up.
                if ($ytId === '' && time() - (int)($playlist['yt_create_at'] ?? 0) < self::SETTLE) {
                    return ['ok' => false, 'error' => 'YouTube has not confirmed the last attempt yet. Try again in a few minutes.'];
                }
                $this->pdo->prepare('UPDATE playlists SET yt_create_at = :t WHERE id = :id')->execute([':t' => time(), ':id' => $pid]);
                $created = $this->call('POST', '/playlists?part=snippet,status', [
                    'snippet' => self::titleFor($playlist),
                    'status' => ['privacyStatus' => $this->settings->get('youtube_export_privacy', 'private') === 'unlisted' ? 'unlisted' : 'private'],
                ]);
                if ($created['ok'] && empty($created['data']['id'])) {
                    $created = ['ok' => false, 'status' => 0, 'error' => 'YouTube did not say which playlist it made.'];
                }
                if (!$created['ok']) {
                    if ($created['status'] >= 400 && $created['status'] < 500) { // a clear no: nothing was made
                        $this->pdo->prepare('UPDATE playlists SET yt_create_at = NULL WHERE id = :id')->execute([':id' => $pid]);
                    }
                    return $created;
                }
                $found['use'] = (string)$created['data']['id'];
            }
            if ($found['use'] !== $ytId || $synced) {
                $ytId = $found['use'];
                $this->pdo->prepare('UPDATE playlists SET yt_playlist_id = :y, yt_synced_at = NULL WHERE id = :id')->execute([':y' => $ytId, ':id' => $pid]);
            }
        }

        $added = 0;
        $removed = 0;
        $skipped = 0;
        $skipReason = '';
        $done = true;
        foreach ($prune ? $have : [] as $vid => $itemId) {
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
                if (!$this->keepLock($pid)) {
                    return ['ok' => true, 'done' => false, 'busy' => true, 'yt_playlist_id' => $ytId, 'added' => $added, 'removed' => 0];
                }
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
            // Nothing landed: don't leave an empty playlist behind, and say why. It can be sent again.
            if (!$have && $this->deleteRemote($ytId)['ok']) {
                $this->pdo->prepare('UPDATE playlists SET yt_playlist_id = NULL, yt_create_at = NULL WHERE id = :id')->execute([':id' => $pid]);
                $ytId = '';
            }
            return ['ok' => false, 'yt_playlist_id' => $ytId, 'added' => 0,
                'error' => 'YouTube refused every song' . ($skipReason !== '' ? ': ' . preg_replace('/^YouTube:\s*/', '', $skipReason) : '.')];
        }
        if ($done && !$prune) {
            $this->pdo->prepare('UPDATE playlists SET yt_synced_at = :t WHERE id = :id')->execute([':t' => gmdate('c'), ':id' => $pid]);
            foreach ($empty as $old) {
                $this->deleteRemote($old); // replaced by the one just filled
            }
        }
        return ['ok' => true, 'done' => $done, 'yt_playlist_id' => $ytId, 'added' => $added, 'removed' => $removed, 'skipped' => $skipped];
    }

    public static function titleFor(array $playlist): array
    {
        return [
            'title' => sprintf('Musca #%02d', (int)($playlist['history_index'] ?? $playlist['id'] ?? 0)),
            'description' => self::DESCRIPTION . ': ' . mb_substr((string)($playlist['title'] ?? ''), 0, 200),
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
