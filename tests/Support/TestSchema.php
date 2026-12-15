<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDO;

/**
 * The sqlite mirror of database/migrations, for suites that swap the real
 * MariaDB connection for an in-memory database. One definition, so a column
 * added to a migration is added here once and every harness sees it.
 */
final class TestSchema
{
    /** An in-memory database with the whole schema already applied. */
    public static function connect(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        self::create($pdo);

        return $pdo;
    }

    public static function create(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                email_verified_at TEXT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT \'user\',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                two_factor_secret TEXT NULL,
                two_factor_enabled_at TEXT NULL,
                two_factor_step INTEGER NULL,
                avatar TEXT NULL,
                avatar_name TEXT NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE user_recovery_codes (
                user_id INTEGER NOT NULL,
                hash TEXT NOT NULL,
                PRIMARY KEY (user_id, hash)
            )'
        );

        $pdo->exec(
            'CREATE TABLE api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NULL,
                last_used_at INTEGER NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE rate_limit_lockouts (
                policy TEXT NOT NULL,
                identity TEXT NOT NULL,
                locked_at INTEGER NOT NULL,
                until INTEGER NOT NULL,
                lock_limit INTEGER NOT NULL,
                lock_window INTEGER NOT NULL,
                PRIMARY KEY (policy, identity)
            )'
        );

        $pdo->exec(
            'CREATE TABLE sent_mail (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sent_at INTEGER NOT NULL,
                transport TEXT NOT NULL,
                from_address TEXT NOT NULL,
                to_addresses TEXT NOT NULL,
                cc_addresses TEXT NOT NULL,
                bcc_addresses TEXT NOT NULL,
                subject TEXT NOT NULL,
                text_body TEXT NULL,
                html_body TEXT NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                kind TEXT NOT NULL,
                title TEXT NOT NULL,
                body TEXT NULL,
                url TEXT NULL,
                created_at INTEGER NOT NULL,
                read_at INTEGER NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE sign_ins (
                id TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL,
                created_at INTEGER NOT NULL,
                last_seen_at INTEGER NOT NULL,
                ip TEXT NULL,
                user_agent TEXT NULL,
                remember_hash TEXT NULL,
                remember_until INTEGER NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE user_preferences (
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                value TEXT NOT NULL,
                PRIMARY KEY (user_id, name)
            )'
        );

        $pdo->exec(
            'CREATE TABLE activity (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                username TEXT NULL,
                method TEXT NOT NULL,
                path TEXT NOT NULL,
                query TEXT NOT NULL DEFAULT \'\',
                status INTEGER NOT NULL,
                duration_ms INTEGER NOT NULL,
                ip TEXT NULL,
                user_agent TEXT NULL,
                referer TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                request_id TEXT NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                module TEXT NOT NULL,
                table_id TEXT NOT NULL,
                old_value TEXT NULL,
                new_value TEXT NULL,
                user_id INTEGER NULL,
                username TEXT NULL,
                message TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job TEXT NOT NULL,
                payload TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                available_at INTEGER NOT NULL,
                reserved_at INTEGER NULL,
                reservation TEXT NULL,
                created_at INTEGER NOT NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE failed_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job TEXT NOT NULL,
                payload TEXT NOT NULL,
                exception TEXT NOT NULL,
                failed_at INTEGER NOT NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE scheduled_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                task TEXT NOT NULL,
                outcome TEXT NOT NULL,
                items INTEGER NULL,
                held_minutes INTEGER NULL,
                error TEXT NULL,
                started_at INTEGER NOT NULL,
                duration_ms INTEGER NULL
            )'
        );

        // Soprano's tables, from here down: database/migrations/20261205_*.
        // Keys and uniques are mirrored because behaviour hangs on them;
        // foreign keys are not, like every table above: SQLite leaves them off.
        $pdo->exec(
            'CREATE TABLE artists (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hash TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                search_name TEXT NULL,
                musicbrainz_id TEXT NULL,
                image TEXT NULL,
                image_checked_at TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE albums (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hash TEXT NOT NULL UNIQUE,
                artist_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                search_title TEXT NULL,
                year INTEGER NULL,
                genre TEXT NULL,
                cover TEXT NULL,
                dominant_color TEXT NULL,
                replaygain_gain REAL NULL,
                replaygain_peak REAL NULL,
                musicbrainz_id TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hash TEXT NOT NULL UNIQUE,
                album_id INTEGER NOT NULL,
                artist_id INTEGER NOT NULL,
                path TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                file_mtime INTEGER NOT NULL,
                mime_type TEXT NOT NULL,
                title TEXT NOT NULL,
                search_title TEXT NULL,
                disc_number INTEGER NULL,
                track_number INTEGER NULL,
                length_ms INTEGER NULL,
                bitrate INTEGER NULL,
                genre TEXT NULL,
                year INTEGER NULL,
                replaygain_gain REAL NULL,
                replaygain_peak REAL NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE track_lyrics (
                track_id INTEGER PRIMARY KEY,
                plain TEXT NULL,
                synced TEXT NULL,
                checked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE track_features (
                track_id INTEGER PRIMARY KEY,
                bpm REAL NULL,
                danceability REAL NULL,
                energy REAL NULL,
                avg_loudness_db REAL NULL,
                dyn_complexity REAL NULL,
                key_root TEXT NULL,
                key_scale TEXT NULL,
                key_strength REAL NULL,
                zcr REAL NULL,
                extractor TEXT NOT NULL,
                error TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE track_transcodes (
                track_id INTEGER PRIMARY KEY,
                needed INTEGER NOT NULL,
                source_mtime INTEGER NOT NULL,
                gain_db REAL NULL,
                bytes INTEGER NULL,
                encoded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE track_plays (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                track_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                ms_played INTEGER NULL,
                skipped INTEGER NULL,
                source TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE track_likes (
                user_id INTEGER NOT NULL,
                track_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, track_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE follows (
                follower_id INTEGER NOT NULL,
                followed_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (follower_id, followed_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE playlists (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hash TEXT NOT NULL UNIQUE,
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                slot TEXT NULL,
                invite_token TEXT NULL UNIQUE,
                public INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (user_id, slot)
            )'
        );

        $pdo->exec(
            'CREATE TABLE playlist_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                playlist_id INTEGER NOT NULL,
                track_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (playlist_id, track_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE playlist_members (
                playlist_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (playlist_id, user_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE radio_stations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hash TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                cover TEXT NULL,
                image TEXT NULL,
                image_checked_at TEXT NULL,
                image_failures INTEGER NOT NULL DEFAULT 0,
                country TEXT NULL,
                province TEXT NULL,
                city TEXT NULL,
                src TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE radio_station_likes (
                user_id INTEGER NOT NULL,
                radio_station_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, radio_station_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE podcasts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hash TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                publisher TEXT NULL,
                description TEXT NULL,
                image TEXT NULL,
                thumbnail TEXT NULL,
                total_episodes INTEGER NULL,
                listennotes_url TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE podcast_likes (
                user_id INTEGER NOT NULL,
                podcast_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, podcast_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE podcast_progress (
                user_id INTEGER NOT NULL,
                episode_id TEXT NOT NULL,
                podcast_hash TEXT NOT NULL,
                podcast_title TEXT NOT NULL,
                episode_title TEXT NOT NULL,
                image TEXT NULL,
                duration_sec INTEGER NULL,
                position_ms INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, episode_id)
            )'
        );
    }
}
