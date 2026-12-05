<?php
declare(strict_types=1);

namespace Musca;

final class HttpClient
{
    public static function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeout = 15
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'Failed to initialize cURL'];
        }

        $formattedHeaders = [];
        foreach ($headers as $k => $v) {
            $formattedHeaders[] = is_int($k) ? $v : ($k . ': ' . $v);
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_USERAGENT => 'Musca/1.0 (+https://github.com/musca)',
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($response === false) {
            return ['status' => $status, 'body' => '', 'json' => null, 'error' => $err ?: 'HTTP request failed'];
        }

        $decoded = json_decode((string)$response, true);
        return [
            'status' => $status,
            'body' => (string)$response,
            'json' => is_array($decoded) ? $decoded : null,
            'error' => null,
        ];
    }

    public static function getJson(string $url, array $headers = [], int $timeout = 15): array
    {
        return self::request('GET', $url, array_merge(['Accept' => 'application/json'], $headers), null, $timeout);
    }

    public static function postForm(string $url, array $params, array $headers = [], int $timeout = 15): array
    {
        return self::request(
            'POST',
            $url,
            array_merge(['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], $headers),
            http_build_query($params),
            $timeout
        );
    }

    public static function postJson(string $url, array $payload, array $headers = [], int $timeout = 15): array
    {
        return self::request(
            'POST',
            $url,
            array_merge(['Content-Type' => 'application/json', 'Accept' => 'application/json'], $headers),
            json_encode($payload, JSON_UNESCAPED_SLASHES),
            $timeout
        );
    }
}
