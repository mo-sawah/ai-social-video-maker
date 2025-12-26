<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class DB {

    const TABLE = 'asvm_jobs';

    public static function table_name() : string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function install() : void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            plan_json LONGTEXT NULL,
            media_json LONGTEXT NULL,
            render_id VARCHAR(64) NULL,
            render_url TEXT NULL,
            output_url TEXT NULL,
            error TEXT NULL,
            attempts INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY status (status),
            KEY updated_at (updated_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function create_job(int $post_id) : int {
        global $wpdb;
        $table = self::table_name();

        // Avoid duplicates for same post (unless failed)
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE post_id=%d AND status IN ('pending','planning','media','rendering','polling') ORDER BY id DESC LIMIT 1", $post_id));
        if ($existing) return (int)$existing;

        $now = current_time('mysql');
        $wpdb->insert($table, [
            'post_id' => $post_id,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d','%s','%s','%s']);

        return (int)$wpdb->insert_id;
    }

    public static function get_jobs(string $status, int $limit = 5) : array {
        global $wpdb;
        $table = self::table_name();
        $limit = max(1, min(50, $limit));
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE status=%s ORDER BY updated_at ASC LIMIT %d", $status, $limit), ARRAY_A) ?: [];
    }

    public static function get_recent_jobs(int $limit = 20) : array {
        global $wpdb;
        $table = self::table_name();
        $limit = max(1, min(200, $limit));
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit), ARRAY_A) ?: [];
    }

    public static function get_job(int $id) : ?array {
        global $wpdb;
        $table = self::table_name();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d", $id), ARRAY_A);
        return $row ?: null;
    }

    public static function update_job(int $id, array $data) : void {
        global $wpdb;
        $table = self::table_name();
        $data['updated_at'] = current_time('mysql');
        $wpdb->update($table, $data, ['id' => $id]);
    }

    public static function fail_job(int $id, string $error) : void {
        self::update_job($id, [
            'status' => 'failed',
            'error' => $error,
        ]);
    }

    public static function mark_complete(int $id, string $output_url) : void {
        self::update_job($id, [
            'status' => 'complete',
            'output_url' => $output_url,
            'error' => null,
        ]);
    }
}
