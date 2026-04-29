<?php
defined( 'ABSPATH' ) || exit;

class SAP_Logger {

    const TABLE = 'sap_logs';

    public static function create_table() {
        global $wpdb;
        $table      = $wpdb->prefix . self::TABLE;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
            post_title  VARCHAR(255)    NOT NULL DEFAULT '',
            platform    VARCHAR(32)     NOT NULL DEFAULT '',
            status      VARCHAR(16)     NOT NULL DEFAULT '',
            message     TEXT,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY post_id  (post_id),
            KEY platform (platform),
            KEY status   (status)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    public static function drop_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query( "DROP TABLE IF EXISTS {$table}" );
    }

    public static function add( $post_id, $post_title, $platform, $status, $message = '' ) {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . self::TABLE,
            [
                'post_id'    => absint( $post_id ),
                'post_title' => sanitize_text_field( $post_title ),
                'platform'   => sanitize_key( $platform ),
                'status'     => sanitize_key( $status ),
                'message'    => sanitize_textarea_field( $message ),
                'created_at' => current_time( 'mysql' ),
            ],
            [ '%d', '%s', '%s', '%s', '%s', '%s' ]
        );
        return $wpdb->insert_id;
    }

    public static function get_logs( $args = [] ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        $defaults = [
            'platform' => '',
            'status'   => '',
            'page'     => 1,
            'per_page' => 20,
        ];
        $args = wp_parse_args( $args, $defaults );

        $where  = '1=1';
        $params = [];

        if ( $args['platform'] ) {
            $where   .= ' AND platform = %s';
            $params[] = $args['platform'];
        }
        if ( $args['status'] ) {
            $where   .= ' AND status = %s';
            $params[] = $args['status'];
        }

        $offset = ( absint( $args['page'] ) - 1 ) * absint( $args['per_page'] );
        $limit  = absint( $args['per_page'] );

        if ( $params ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, [ $limit, $offset ] ) ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
            $rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}" );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        }

        return [ 'rows' => $rows ?: [], 'total' => $total ];
    }

    public static function clear() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . self::TABLE );
    }
}
