<?php
if (!defined('ABSPATH')) exit;

/** Tables, settings and small shared helpers. */
final class WPMC_DB {
    const VER = '8';   // 8 (1.24.0): quarantine.restore_data (Media Library items moved as a whole)
    /** Days a moved file stays restorable. */
    const RETENTION = [3, 7, 10, 30];

    static function t($name) {
        global $wpdb;
        return $wpdb->prefix . 'wpmc_' . $name;
    }

    static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE " . self::t('files') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  path_hash char(32) NOT NULL,
  path text NOT NULL,
  base varchar(191) NOT NULL,
  role varchar(16) NOT NULL DEFAULT '',
  att_id bigint(20) unsigned NOT NULL DEFAULT 0,
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  mtime int(10) unsigned NOT NULL DEFAULT 0,
  on_disk tinyint(1) NOT NULL DEFAULT 0,
  w int(10) unsigned NOT NULL DEFAULT 0,
  h int(10) unsigned NOT NULL DEFAULT 0,
  sha char(64) DEFAULT NULL,
  ahash bigint(20) DEFAULT NULL,
  sig varchar(1100) DEFAULT NULL,
  deep text DEFAULT NULL,
  refs int(10) unsigned NOT NULL DEFAULT 0,
  idrefs int(10) unsigned NOT NULL DEFAULT 0,
  grp bigint(20) unsigned NOT NULL DEFAULT 0,
  grp_kind varchar(8) NOT NULL DEFAULT '',
  decision varchar(12) NOT NULL DEFAULT '',
  cat varchar(8) NOT NULL DEFAULT '',
  reason varchar(190) NOT NULL DEFAULT '',
  keeper bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY path_hash (path_hash),
  KEY base (base),
  KEY role (role),
  KEY grp (grp),
  KEY decision (decision,cat),
  KEY size (size),
  KEY sha (sha)
) $c;");
        dbDelta("CREATE TABLE " . self::t('edges') . " (
  a bigint(20) unsigned NOT NULL,
  b bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (a,b)
) $c;");
        // Where each image is used: one row per place (post, meta field, setting, theme file) found by the scan.
        dbDelta("CREATE TABLE " . self::t('refs') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  file_id bigint(20) unsigned NOT NULL DEFAULT 0,
  att_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(8) NOT NULL DEFAULT '',
  obj bigint(20) unsigned NOT NULL DEFAULT 0,
  okey varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY file_id (file_id),
  KEY att_id (att_id)
) $c;");
        // WebP and AVIF copies this plugin made (only these are ever deleted by it). status / avif_status: ok, bigger, skip, fail, gone ('' = AVIF not tried yet).
        dbDelta("CREATE TABLE " . self::t('webp') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  path_hash char(32) NOT NULL,
  path text NOT NULL,
  src_size bigint(20) unsigned NOT NULL DEFAULT 0,
  src_mtime int(10) unsigned NOT NULL DEFAULT 0,
  webp_size bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(8) NOT NULL DEFAULT '',
  avif_size bigint(20) unsigned NOT NULL DEFAULT 0,
  avif_status varchar(8) NOT NULL DEFAULT '',
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY path_hash (path_hash),
  KEY status (status)
) $c;");
        dbDelta("CREATE TABLE " . self::t('scanfiles') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  abspath text NOT NULL,
  PRIMARY KEY  (id)
) $c;");
        dbDelta("CREATE TABLE " . self::t('quarantine') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  rel_path text NOT NULL,
  q_rel text NOT NULL,
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  sha char(64) NOT NULL DEFAULT '',
  reason varchar(190) NOT NULL DEFAULT '',
  keeper_path text NOT NULL,
  created datetime NOT NULL,
  expires datetime NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'quarantined',
  att_id bigint(20) unsigned NOT NULL DEFAULT 0,
  restore_meta varchar(32) NOT NULL DEFAULT '',
  restore_data longtext,
  PRIMARY KEY  (id),
  KEY status (status,expires)
) $c;");
        // JPEG/PNG compression (Pro): one row per file looked at. status: ok, pending, undone, bigger, skip, fail, gone.
        dbDelta("CREATE TABLE " . self::t('opt') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  path_hash char(32) NOT NULL,
  path text NOT NULL,
  kind varchar(4) NOT NULL DEFAULT '',
  src_size bigint(20) unsigned NOT NULL DEFAULT 0,
  new_size bigint(20) unsigned NOT NULL DEFAULT 0,
  new_mtime int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(8) NOT NULL DEFAULT '',
  reason varchar(190) NOT NULL DEFAULT '',
  backup_rel text NOT NULL,
  created datetime NOT NULL,
  expires datetime NOT NULL,
  att_id bigint(20) unsigned NOT NULL DEFAULT 0,
  origin varchar(12) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY path_hash (path_hash),
  KEY status (status)
) $c;");
        delete_option('wpmc_last_audit');   // large leftover of versions before 1.8
        update_option('wpmc_db_ver', self::VER, false);
        if (class_exists('WPMC_Unused', false)) WPMC_Unused::rebuild_index();   // the 404 watch of quarantined files (1.24.0)
    }

    static function maybe_install() {
        if (get_option('wpmc_db_ver') !== self::VER) self::install();
    }

    static function settings() {
        $s = get_option('wpmc_settings', []);
        $s = wp_parse_args(is_array($s) ? $s : [], ['retention' => 30, 'grace_days' => 7, 'unused_days' => 30]);
        $s['retention']   = self::snap_retention($s['retention']);
        $s['grace_days']  = max(1, min(90, (int) $s['grace_days']));
        $s['unused_days'] = max(1, min(365, (int) $s['unused_days']));   // 1.24.0: Media Library items uploaded more recently are never offered
        return $s;
    }

    /** Nearest allowed retention at or above $d (older versions allowed any number of days); never below 3, never above 30. */
    static function snap_retention($d) {
        $d = (int) $d;
        foreach (self::RETENTION as $o) if ($o >= $d) return $o;
        return self::RETENTION[count(self::RETENTION) - 1];
    }

    static function qtoken() {
        $t = get_option('wpmc_qtoken');
        if (!is_string($t) || !preg_match('/^[a-z0-9]{16}$/', $t)) {
            $t = strtolower(wp_generate_password(16, false, false));
            update_option('wpmc_qtoken', $t, false);
        }
        return $t;
    }

    static function lc($s) {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }
}
