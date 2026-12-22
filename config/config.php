<?php
declare(strict_types=1);

/**
 * Musca Configuration
 *
 * By default, Musca uses SQLite stored in /data/musca.sqlite for zero-setup hosting.
 * To use MySQL/MariaDB instead, change 'driver' to 'mysql' and fill in the mysql settings.
 */
// Private data folder (SQLite database + encryption key). The web server must never serve it.
// Apache uses data/.htaccess; nginx ignores that file, so block the folder in nginx too
// (see nginx.conf.example). Best: move it outside the web root and set MUSCA_DATA_DIR,
// or rename it to something hard to guess and point MUSCA_DATA_DIR at the new path.
$musca_data_dir = getenv('MUSCA_DATA_DIR') ?: __DIR__ . '/../data';

return [
    'app_name' => 'MUSCA',
    'data_dir' => $musca_data_dir,
    'db' => [
        'driver' => getenv('MUSCA_DB_DRIVER') ?: 'sqlite', // 'sqlite' or 'mysql'
        'sqlite_path' => $musca_data_dir . '/musca.sqlite',
        'mysql' => [
            'host' => getenv('MUSCA_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('MUSCA_MYSQL_PORT') ?: 3306),
            'database' => getenv('MUSCA_MYSQL_DB') ?: 'musca',
            'username' => getenv('MUSCA_MYSQL_USER') ?: 'musca',
            'password' => getenv('MUSCA_MYSQL_PASS') ?: '',
            'charset' => 'utf8mb4',
        ],
    ],
    'session' => [
        'name' => 'musca_sid',
        'lifetime' => 86400 * 14, // 14 days since the last visit
        // "Remember me" token: signs the browser back in when its session is gone.
        'remember_lifetime' => 86400 * 60, // 60 days since it was last used
    ],
    // Optional: set a fixed 64-hex-char encryption key via env, otherwise auto-generated in data/.app_key
    'app_key' => getenv('MUSCA_APP_KEY') ?: '',
    // Daily playlist size
    'daily_playlist_limit' => 20,
    // Weekly index refresh interval in seconds (7 days)
    'index_refresh_interval' => 7 * 86400,
];
