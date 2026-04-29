<?php
/**
 * Plugin Name:       Social Auto Publisher
 * Plugin URI:        https://github.com/your-repo/social-auto-publisher
 * Description:       Automatically publish WordPress posts to Facebook, Instagram, and LinkedIn via a secure relay server.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Your Name
 * License:           GPL v2 or later
 * Text Domain:       social-auto-publisher
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'SAP_VERSION',     '1.0.0' );
define( 'SAP_FILE',        __FILE__ );
define( 'SAP_DIR',         plugin_dir_path( __FILE__ ) );
define( 'SAP_URL',         plugin_dir_url( __FILE__ ) );
define( 'SAP_PLUGIN_SLUG', 'social-auto-publisher' );

require_once SAP_DIR . 'includes/class-sap-logger.php';
require_once SAP_DIR . 'includes/class-sap-relay.php';
require_once SAP_DIR . 'includes/class-sap-publisher.php';
require_once SAP_DIR . 'includes/class-sap-admin.php';
require_once SAP_DIR . 'includes/class-sap-meta-box.php';

register_activation_hook(   __FILE__, 'sap_activate' );
register_deactivation_hook( __FILE__, 'sap_deactivate' );

function sap_activate() {
    SAP_Logger::create_table();

    $relay_url = get_option( 'sap_relay_url', '' );
    if ( $relay_url ) {
        $relay = new SAP_Relay( $relay_url );
        $token = $relay->register_site();
        if ( $token && ! is_wp_error( $token ) ) {
            update_option( 'sap_site_token', $token );
        }
    }
}

function sap_deactivate() {
    // Cron cleanup
    wp_clear_scheduled_hook( 'sap_publish_event' );
}

function sap_uninstall() {
    SAP_Logger::drop_table();

    $relay_url  = get_option( 'sap_relay_url', '' );
    $site_token = get_option( 'sap_site_token', '' );
    if ( $relay_url && $site_token ) {
        $relay = new SAP_Relay( $relay_url );
        $relay->unregister_site( $site_token );
    }

    $options = [
        'sap_relay_url', 'sap_site_token',
        'sap_fb_connection', 'sap_li_connection',
        'sap_settings',
    ];
    foreach ( $options as $opt ) {
        delete_option( $opt );
    }
}
register_uninstall_hook( __FILE__, 'sap_uninstall' );

function sap_init() {
    load_plugin_textdomain( 'social-auto-publisher', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

    $admin = new SAP_Admin();
    $admin->init();

    $meta_box = new SAP_Meta_Box();
    $meta_box->init();

    $publisher = new SAP_Publisher();
    $publisher->init();
}
add_action( 'plugins_loaded', 'sap_init' );
