<?php

declare(strict_types=1);

namespace EventImporter\Database;

/**
 * Custom tables. Bump VERSION after any change: dbDelta() applies the diff on next load.
 *
 * Time convention:
 *  - created_at / updated_at / started_at / finished_at: UTC;
 *  - eia_events.start_at / end_at: local event time in Europe/Madrid (as MEC stores it).
 */
final class Schema
{
    public const VERSION = '3';
    public const VERSION_OPTION = 'eia_db_version';

    public static function eventsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'eia_events';
    }

    public static function logsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'eia_logs';
    }

    public static function runsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'eia_runs';
    }

    public static function maybeUpgrade(): void
    {
        if (get_option(self::VERSION_OPTION) !== self::VERSION) {
            self::install();
        }
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $collate = $wpdb->get_charset_collate();
        $events  = self::eventsTable();
        $logs    = self::logsTable();
        $runs    = self::runsTable();

        // dbDelta is picky: one column per line, two spaces after PRIMARY KEY, KEY instead of INDEX.
        dbDelta([
            "CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_id varchar(64) NOT NULL,
  external_id varchar(191) NOT NULL,
  external_url text NULL,
  hash char(40) NOT NULL,
  source_version varchar(64) NOT NULL DEFAULT '',
  content_hash char(40) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'new',
  reason_code varchar(32) NOT NULL DEFAULT '',
  status_reason text NULL,
  title varchar(255) NOT NULL DEFAULT '',
  title_norm varchar(255) NOT NULL DEFAULT '',
  start_at datetime NULL,
  end_at datetime NULL,
  all_day tinyint(1) NOT NULL DEFAULT 0,
  is_recurring tinyint(1) NOT NULL DEFAULT 0,
  city varchar(100) NOT NULL DEFAULT '',
  city_norm varchar(100) NOT NULL DEFAULT '',
  venue varchar(255) NOT NULL DEFAULT '',
  raw_data longtext NULL,
  normalized_data longtext NULL,
  ai_data longtext NULL,
  post_ids text NULL,
  duplicate_of bigint(20) unsigned NULL,
  match_score smallint(5) unsigned NULL,
  dedup_ignore text NULL,
  error text NULL,
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  last_run_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hash (hash),
  KEY source_status (source_id,status),
  KEY status (status),
  KEY start_city (start_at,city_norm),
  KEY duplicate_of (duplicate_of)
) {$collate};",
            "CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NULL,
  level varchar(10) NOT NULL,
  source_id varchar(64) NULL,
  event_id bigint(20) unsigned NULL,
  message text NOT NULL,
  context longtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY run_id (run_id),
  KEY event_id (event_id),
  KEY level_created (level,created_at),
  KEY created_at (created_at)
) {$collate};",
            "CREATE TABLE {$runs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_id varchar(64) NULL,
  trigger_type varchar(20) NOT NULL DEFAULT 'cron',
  status varchar(20) NOT NULL DEFAULT 'running',
  message text NULL,
  found int(10) unsigned NOT NULL DEFAULT 0,
  created int(10) unsigned NOT NULL DEFAULT 0,
  updated int(10) unsigned NOT NULL DEFAULT 0,
  duplicates int(10) unsigned NOT NULL DEFAULT 0,
  review int(10) unsigned NOT NULL DEFAULT 0,
  rejected int(10) unsigned NOT NULL DEFAULT 0,
  errors int(10) unsigned NOT NULL DEFAULT 0,
  ai_requests int(10) unsigned NOT NULL DEFAULT 0,
  started_at datetime NOT NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY source_started (source_id,started_at),
  KEY started_at (started_at)
) {$collate};",
        ]);

        update_option(self::VERSION_OPTION, self::VERSION, false);
    }

    public static function drop(): void
    {
        global $wpdb;
        foreach ([self::eventsTable(), self::logsTable(), self::runsTable()] as $table) {
            $wpdb->query("DROP TABLE IF EXISTS `{$table}`"); // phpcs:ignore WordPress.DB.PreparedSQL -- table name is internal
        }
        delete_option(self::VERSION_OPTION);
    }
}
