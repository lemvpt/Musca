<?php
declare(strict_types=1);

namespace Musca;

use RuntimeException;

final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private string $key;

    public function __construct(array $config)
    {
        $hex = trim((string)($config['app_key'] ?? ''));
        if ($hex === '') {
            $keyFile = rtrim((string)($config['data_dir'] ?? (__DIR__ . '/../data')), '/') . '/.app_key';
            if (is_file($keyFile)) {
                $hex = trim((string)file_get_contents($keyFile));
            } else {
                $hex = bin2hex(random_bytes(32));
                $dir = dirname($keyFile);
                if (!is_dir($dir)) {
                    mkdir($dir, 0750, true);
                }
                file_put_contents($keyFile, $hex);
                @chmod($keyFile, 0600);
            }
        }

        $raw = @hex2bin($hex);
        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException('Invalid application encryption key.');
        }
        $this->key = $raw;
    }

    public function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        if ($payload === '') {
            return '';
        }
        if (!str_starts_with($payload, 'v1:')) {
            return $payload;
        }
        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plaintext === false ? '' : $plaintext;
    }
}
