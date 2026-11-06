<?php
if (!defined('ABSPATH')) exit;

/**
 * Short database locks for the family (module switches, one-time set-up). add_option() is not atomic (it uses
 * INSERT ... ON DUPLICATE KEY UPDATE); this inserts the lock row with INSERT IGNORE, the technique of
 * WP_Upgrader::create_lock(). A lock left by a request that died is broken after $stale seconds.
 */
final class WPSiteChecker_Family_Lock {

    private static function name($name) { return 'wpsitechecker_lock_' . sanitize_key((string) $name); }

    /** Try to take the lock once. */
    static function acquire($name, $stale = 60) {
        global $wpdb;
        $opt = self::name($name);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock row, must hit the database.
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'off')", $opt, (string) time()))) return true;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- fresh lock state, not from the cache.
        $since = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `$wpdb->options` WHERE option_name = %s", $opt));
        if (null !== $since && (int) $since > time() - (int) $stale) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- break a left-over lock (only the value we read).
        $wpdb->query($wpdb->prepare("DELETE FROM `$wpdb->options` WHERE option_name = %s AND option_value = %s", $opt, (string) $since));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock row.
        return (bool) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'off')", $opt, (string) time()));
    }

    /** Take the lock, waiting up to $wait seconds (for a quick read-modify-write by an administrator). */
    static function wait($name, $stale = 30, $wait = 5) {
        $until = microtime(true) + $wait;
        do {
            if (self::acquire($name, $stale)) return true;
            usleep(100000);
        } while (microtime(true) < $until);
        return false;
    }

    static function release($name) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row.
        $wpdb->query($wpdb->prepare("DELETE FROM `$wpdb->options` WHERE option_name = %s", self::name($name)));
        wp_cache_delete(self::name($name), 'options');
    }

    /**
     * An option read from the database, past the in-request and persistent caches (another request may have changed
     * it a moment ago).
     */
    static function fresh_option($name, $default = false) {
        wp_cache_delete($name, 'options');
        foreach (['notoptions', 'alloptions'] as $g) {
            $c = wp_cache_get($g, 'options');
            if (is_array($c) && isset($c[$name])) { unset($c[$name]); wp_cache_set($g, $c, 'options'); }
        }
        return get_option($name, $default);
    }
}
