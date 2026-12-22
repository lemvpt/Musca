<?php
declare(strict_types=1);

namespace Musca;

use PDO;

/**
 * Each user's favourite songs. A favourite is a copy of the song and where it plays, so it stays
 * when the playlist it came from is deleted. One song (same artist and title) is saved once per user.
 */
final class Favourites
{
    private const FIELDS = 'id, track_key, artist_name, title, album_name, release_year, duration_sec,
        source_type, source_id, source_url, artwork_url, alt_sources, created_at';

    public function __construct(private PDO $pdo, private int $userId)
    {
    }

    public static function key(string $artist, string $title): string
    {
        return RecommendationEngine::trackKey($artist, $title);
    }

    /** All favourites, newest first. */
    public function all(): array
    {
        $st = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM favourites WHERE user_id = :u ORDER BY id DESC');
        $st->execute([':u' => $this->userId]);
        return array_map([$this, 'shape'], $st->fetchAll());
    }

    public function get(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM favourites WHERE id = :id AND user_id = :u');
        $st->execute([':id' => $id, ':u' => $this->userId]);
        $row = $st->fetch();
        return $row ? $this->shape($row) : null;
    }

    /** Save a playlist track as a favourite (or return the one already saved). */
    public function addFromPlaylistTrack(int $trackId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM playlist_tracks WHERE id = :id');
        $st->execute([':id' => $trackId]);
        $t = $st->fetch();
        if (!$t) {
            return null;
        }
        $key = self::key((string)$t['artist_name'], (string)$t['title']);
        if ($key === '::') {
            return null;
        }
        $existing = $this->findByKey($key);
        if ($existing) {
            return $existing;
        }
        $this->pdo->prepare(
            'INSERT INTO favourites (user_id, track_key, artist_name, title, album_name, release_year, duration_sec,
                source_type, source_id, source_url, artwork_url, alt_sources, created_at)
             VALUES (:u, :k, :a, :t, :al, :y, :d, :st, :sid, :surl, :art, :alt, :c)'
        )->execute([
            ':u' => $this->userId,
            ':k' => mb_substr($key, 0, 250),
            ':a' => $t['artist_name'],
            ':t' => $t['title'],
            ':al' => $t['album_name'] ?? null,
            ':y' => ($t['release_year'] ?? null) !== null ? (int)$t['release_year'] : null,
            ':d' => (int)($t['duration_sec'] ?? 0),
            ':st' => $t['source_type'] ?? null,
            ':sid' => $t['source_id'] ?? null,
            ':surl' => $t['source_url'] ?? null,
            ':art' => $t['artwork_url'] ?? null,
            ':alt' => $t['alt_sources'] ?? null,
            ':c' => gmdate('c'),
        ]);
        return $this->get((int)$this->pdo->lastInsertId());
    }

    public function findByKey(string $key): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM favourites WHERE user_id = :u AND track_key = :k LIMIT 1');
        $st->execute([':u' => $this->userId, ':k' => $key]);
        $row = $st->fetch();
        return $row ? $this->shape($row) : null;
    }

    public function remove(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM favourites WHERE id = :id AND user_id = :u');
        $st->execute([':id' => $id, ':u' => $this->userId]);
        return $st->rowCount() > 0;
    }

    public function removeByKey(string $key): bool
    {
        $st = $this->pdo->prepare('DELETE FROM favourites WHERE track_key = :k AND user_id = :u');
        $st->execute([':k' => $key, ':u' => $this->userId]);
        return $st->rowCount() > 0;
    }

    /** Look up a playable source again (the saved one stopped working, or there was none). */
    public function resolve(int $id, SourceResolver $resolver): ?array
    {
        $fav = $this->get($id);
        if ($fav === null) {
            return null;
        }
        $res = $resolver->resolvePlayable($fav);
        if ($res === null) {
            return null;
        }
        $this->pdo->prepare(
            'UPDATE favourites SET source_type = :st, source_id = :sid, source_url = :surl, artwork_url = :art, alt_sources = :alt,
                duration_sec = CASE WHEN duration_sec > 0 THEN duration_sec ELSE :d END
             WHERE id = :id AND user_id = :u'
        )->execute([
            ':st' => $res['source_type'],
            ':sid' => $res['source_id'],
            ':surl' => $res['source_url'],
            ':art' => $res['artwork_url'] ?? $fav['artwork_url'],
            ':alt' => !empty($res['alt_sources']) ? json_encode($res['alt_sources'], JSON_UNESCAPED_SLASHES) : null,
            ':d' => (int)($res['duration_sec'] ?? 0),
            ':id' => $id,
            ':u' => $this->userId,
        ]);
        return $this->get($id);
    }

    /** The player switched to another video: keep it. Only ids from the favourite's own alternates. */
    public function setSource(int $id, string $videoId): bool
    {
        $fav = $this->get($id);
        if ($fav === null) {
            return false;
        }
        $chosen = null;
        $rest = [];
        foreach (json_decode((string)($fav['alt_sources'] ?? ''), true) ?: [] as $a) {
            if ($chosen === null && ($a['id'] ?? '') === $videoId) {
                $chosen = $a;
            } else {
                $rest[] = $a;
            }
        }
        if ($chosen === null) {
            return false;
        }
        $type = ($chosen['t'] ?? 'youtube') === 'ytmusic' ? 'ytmusic' : 'youtube';
        $this->pdo->prepare(
            'UPDATE favourites SET source_type = :t, source_id = :sid, source_url = :u, alt_sources = :alt WHERE id = :id AND user_id = :uid'
        )->execute([
            ':t' => $type,
            ':sid' => $videoId,
            ':u' => SourceResolver::youtubeUrl($type, $videoId),
            ':alt' => $rest ? json_encode($rest, JSON_UNESCAPED_SLASHES) : null,
            ':id' => $id,
            ':uid' => $this->userId,
        ]);
        return true;
    }

    private function shape(array $r): array
    {
        $r['id'] = (int)$r['id'];
        $r['duration_sec'] = (int)$r['duration_sec'];
        $r['release_year'] = $r['release_year'] !== null ? (int)$r['release_year'] : null;
        return $r;
    }
}
