<?php
defined( 'ABSPATH' ) || exit;

class SAP_Admin {

    public function init() {
        add_action( 'admin_menu',            [ $this, 'add_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
        add_action( 'wp_ajax_sap_save_settings',    [ $this, 'ajax_save_settings' ] );
        add_action( 'wp_ajax_sap_test_relay',        [ $this, 'ajax_test_relay' ] );
        add_action( 'wp_ajax_sap_connect_platform',  [ $this, 'ajax_connect_platform' ] );
        add_action( 'wp_ajax_sap_disconnect',        [ $this, 'ajax_disconnect' ] );
        add_action( 'wp_ajax_sap_test_platform',     [ $this, 'ajax_test_platform' ] );
        add_action( 'wp_ajax_sap_clear_logs',        [ $this, 'ajax_clear_logs' ] );
        add_action( 'wp_ajax_sap_get_logs',          [ $this, 'ajax_get_logs' ] );
        add_action( 'wp_ajax_sap_register_site',     [ $this, 'ajax_register_site' ] );
        add_action( 'admin_init',                    [ $this, 'handle_oauth_return' ] );
    }

    // ── Menu ──────────────────────────────────────────────────────────────────

    public function add_menu() {
        add_options_page(
            __( 'Social Auto Publisher', 'social-auto-publisher' ),
            __( 'Social Auto Publisher', 'social-auto-publisher' ),
            'manage_options',
            SAP_PLUGIN_SLUG,
            [ $this, 'render_page' ]
        );
    }

    // ── Assets ────────────────────────────────────────────────────────────────

    public function enqueue( $hook ) {
        if ( $hook !== 'settings_page_' . SAP_PLUGIN_SLUG ) return;

        wp_enqueue_style(
            'sap-admin',
            SAP_URL . 'assets/admin.css',
            [],
            SAP_VERSION
        );
        wp_enqueue_script(
            'sap-admin',
            SAP_URL . 'assets/admin.js',
            [ 'jquery' ],
            SAP_VERSION,
            true
        );
        wp_localize_script( 'sap-admin', 'SAP', [
            'ajax_url'    => admin_url( 'admin-ajax.php' ),
            'nonce'       => wp_create_nonce( 'sap_nonce' ),
            'relay_url'   => get_option( 'sap_relay_url', '' ),
            'site_token'  => get_option( 'sap_site_token', '' ),
            'fb_conn'     => get_option( 'sap_fb_connection', [] ),
            'li_conn'     => get_option( 'sap_li_connection', [] ),
            'settings'    => get_option( 'sap_settings', [] ),
            'i18n'        => [
                'connecting'   => __( 'Connecting…', 'social-auto-publisher' ),
                'connected'    => __( 'Connected', 'social-auto-publisher' ),
                'disconnected' => __( 'Disconnected', 'social-auto-publisher' ),
                'error'        => __( 'Error', 'social-auto-publisher' ),
                'saving'       => __( 'Saving…', 'social-auto-publisher' ),
                'saved'        => __( 'Saved', 'social-auto-publisher' ),
                'testing'      => __( 'Testing…', 'social-auto-publisher' ),
                'ok'           => __( 'OK', 'social-auto-publisher' ),
            ],
        ] );
    }

    // ── OAuth return handler ──────────────────────────────────────────────────

    public function handle_oauth_return() {
        if ( ! is_admin() ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $platform = isset( $_GET['sap_connected'] ) ? sanitize_key( $_GET['sap_connected'] ) : '';
        $error    = isset( $_GET['sap_error'] )     ? sanitize_key( $_GET['sap_error'] )     : '';
        // phpcs:enable

        if ( ! $platform && ! $error ) return;

        // Verify nonce echoed back in the URL
        $nonce = isset( $_GET['sap_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['sap_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! wp_verify_nonce( $nonce, 'sap_connect_' . ( $platform ?: $error ) ) ) {
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-error"><p>' . esc_html__( 'OAuth security check failed.', 'social-auto-publisher' ) . '</p></div>';
            } );
            return;
        }

        if ( $error ) {
            $msg = isset( $_GET['sap_message'] ) ? sanitize_text_field( wp_unslash( $_GET['sap_message'] ) ) : 'Connection failed'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            set_transient( 'sap_admin_error', $msg, 30 );
            return;
        }

        // Decode payload
        $raw = isset( $_GET['payload'] ) ? sanitize_text_field( wp_unslash( $_GET['payload'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! $raw ) return;

        $payload = json_decode( base64_decode( strtr( $raw, '-_', '+/' ) ), true ); // base64url decode
        if ( ! $payload ) {
            set_transient( 'sap_admin_error', 'Invalid payload from relay', 30 );
            return;
        }

        if ( $platform === 'facebook' ) {
            update_option( 'sap_fb_connection', [
                'profile' => $payload['profile'] ?? [],
                'pages'   => $payload['pages']   ?? [],
            ] );
        } elseif ( $platform === 'linkedin' ) {
            update_option( 'sap_li_connection', [
                'profile' => $payload['profile'] ?? [],
                'orgs'    => $payload['orgs']    ?? [],
            ] );
        }

        set_transient( 'sap_admin_notice', ucfirst( $platform ) . ' connected successfully!', 30 );
    }

    // ── Main page ─────────────────────────────────────────────────────────────

    public function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'setup'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $fb_conn    = get_option( 'sap_fb_connection', [] );
        $li_conn    = get_option( 'sap_li_connection', [] );
        $settings   = get_option( 'sap_settings', [] );
        $relay_url  = get_option( 'sap_relay_url', '' );

        $notice = get_transient( 'sap_admin_notice' );
        $error  = get_transient( 'sap_admin_error' );
        if ( $notice ) delete_transient( 'sap_admin_notice' );
        if ( $error )  delete_transient( 'sap_admin_error' );
        ?>
        <div class="wrap sap-wrap">
            <h1><?php esc_html_e( 'Social Auto Publisher', 'social-auto-publisher' ); ?></h1>

            <?php if ( $notice ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
            <?php endif; ?>
            <?php if ( $error ) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper sap-tabs" id="sap-tabs">
                <?php
                $tabs = [
                    'setup'     => __( 'Setup', 'social-auto-publisher' ),
                    'facebook'  => __( 'Facebook', 'social-auto-publisher' ),
                    'instagram' => __( 'Instagram', 'social-auto-publisher' ),
                    'linkedin'  => __( 'LinkedIn', 'social-auto-publisher' ),
                    'general'   => __( 'General', 'social-auto-publisher' ),
                    'logs'      => __( 'Logs', 'social-auto-publisher' ),
                ];
                foreach ( $tabs as $slug => $label ) {
                    $url   = admin_url( 'options-general.php?page=' . SAP_PLUGIN_SLUG . '&tab=' . $slug );
                    $class = $active_tab === $slug ? 'nav-tab nav-tab-active' : 'nav-tab';
                    echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
                }
                ?>
            </nav>

            <div class="sap-tab-content">
                <?php
                switch ( $active_tab ) {
                    case 'setup':     $this->tab_setup( $relay_url ); break;
                    case 'facebook':  $this->tab_facebook( $fb_conn, $settings ); break;
                    case 'instagram': $this->tab_instagram( $fb_conn, $settings ); break;
                    case 'linkedin':  $this->tab_linkedin( $li_conn, $settings ); break;
                    case 'general':   $this->tab_general( $settings ); break;
                    case 'logs':      $this->tab_logs(); break;
                }
                ?>
            </div>
        </div>
        <?php
    }

    // ── Tab: Setup ────────────────────────────────────────────────────────────

    private function tab_setup( $relay_url ) {
        ?>
        <div class="sap-card">
            <h2><?php esc_html_e( 'Relay Server Setup', 'social-auto-publisher' ); ?></h2>
            <p><?php esc_html_e( 'Deploy the relay server (Component 1) and paste its URL here. You only need to do this once.', 'social-auto-publisher' ); ?></p>

            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Relay Server URL', 'social-auto-publisher' ); ?></th>
                    <td>
                        <input type="url" id="sap-relay-url" class="regular-text" value="<?php echo esc_url( $relay_url ); ?>" placeholder="https://your-relay.railway.app">
                        <button class="button" id="sap-save-relay-url"><?php esc_html_e( 'Save & Register', 'social-auto-publisher' ); ?></button>
                        <span id="sap-relay-status" class="sap-status"></span>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Relay Connection', 'social-auto-publisher' ); ?></th>
                    <td>
                        <button class="button" id="sap-test-relay"><?php esc_html_e( 'Test Connection', 'social-auto-publisher' ); ?></button>
                        <span id="sap-relay-test-result" class="sap-status"></span>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Site Token', 'social-auto-publisher' ); ?></th>
                    <td>
                        <code id="sap-site-token"><?php echo esc_html( get_option( 'sap_site_token', '(not registered yet)' ) ); ?></code>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    // ── Tab: Facebook ─────────────────────────────────────────────────────────

    private function tab_facebook( $fb_conn, $settings ) {
        $connected = ! empty( $fb_conn['profile'] );
        $profile   = $fb_conn['profile'] ?? [];
        $pages     = $fb_conn['pages']   ?? [];
        $sel_page  = $settings['fb_page_id'] ?? ( $pages[0]['id'] ?? '' );
        ?>
        <div class="sap-card">
            <h2><?php esc_html_e( 'Facebook Connection', 'social-auto-publisher' ); ?></h2>

            <?php if ( $connected ) : ?>
                <div class="sap-connected-badge">
                    <?php if ( ! empty( $profile['picture'] ) ) : ?>
                        <img src="<?php echo esc_url( $profile['picture'] ); ?>" width="32" height="32" class="sap-avatar">
                    <?php endif; ?>
                    <span class="sap-dot sap-dot--green"></span>
                    <?php echo esc_html( sprintf( __( 'Connected as: %s', 'social-auto-publisher' ), $profile['name'] ?? '' ) ); ?>
                    <button class="button button-small sap-disconnect" data-platform="facebook"><?php esc_html_e( 'Disconnect', 'social-auto-publisher' ); ?></button>
                </div>

                <?php if ( $pages ) : ?>
                    <table class="form-table">
                        <tr>
                            <th><?php esc_html_e( 'Post to Page', 'social-auto-publisher' ); ?></th>
                            <td>
                                <select id="sap-fb-page" name="sap_fb_page">
                                    <?php foreach ( $pages as $page ) : ?>
                                        <option value="<?php echo esc_attr( $page['id'] ); ?>" <?php selected( $sel_page, $page['id'] ); ?>>
                                            <?php echo esc_html( $page['name'] ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" id="sap-save-fb-page"><?php esc_html_e( 'Save', 'social-auto-publisher' ); ?></button>
                            </td>
                        </tr>
                    </table>
                <?php else : ?>
                    <p class="description"><?php esc_html_e( 'No Pages found. Make sure you granted page management permissions during the OAuth flow.', 'social-auto-publisher' ); ?></p>
                <?php endif; ?>

            <?php else : ?>
                <p><?php esc_html_e( 'Not connected. Click below to connect your Facebook account.', 'social-auto-publisher' ); ?></p>
                <button class="button button-primary sap-connect-btn" data-platform="facebook">
                    <?php esc_html_e( 'Connect Facebook Account', 'social-auto-publisher' ); ?>
                </button>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── Tab: Instagram ────────────────────────────────────────────────────────

    private function tab_instagram( $fb_conn, $settings ) {
        $fb_connected = ! empty( $fb_conn['profile'] );
        $pages        = $fb_conn['pages'] ?? [];
        $ig_accounts  = array_filter( array_column( $pages, 'instagram' ) );
        $sel_ig       = $settings['ig_account_id'] ?? ( $ig_accounts[0]['id'] ?? '' );
        ?>
        <div class="sap-card">
            <h2><?php esc_html_e( 'Instagram Connection', 'social-auto-publisher' ); ?></h2>

            <?php if ( ! $fb_connected ) : ?>
                <p><?php esc_html_e( 'Instagram requires a Facebook connection first. Please connect Facebook first.', 'social-auto-publisher' ); ?></p>
            <?php elseif ( empty( $ig_accounts ) ) : ?>
                <p><?php esc_html_e( 'No Instagram Business accounts found linked to your Facebook Pages. Make sure your Instagram account is a Business account and is linked to one of your Pages.', 'social-auto-publisher' ); ?></p>
            <?php else : ?>
                <div class="sap-connected-badge">
                    <span class="sap-dot sap-dot--green"></span>
                    <?php esc_html_e( 'Instagram accounts found:', 'social-auto-publisher' ); ?>
                </div>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e( 'Post to Account', 'social-auto-publisher' ); ?></th>
                        <td>
                            <select id="sap-ig-account" name="sap_ig_account">
                                <?php foreach ( $ig_accounts as $ig ) : ?>
                                    <option value="<?php echo esc_attr( $ig['id'] ); ?>" <?php selected( $sel_ig, $ig['id'] ); ?>>
                                        @<?php echo esc_html( $ig['username'] ?: $ig['name'] ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button class="button" id="sap-save-ig-account"><?php esc_html_e( 'Save', 'social-auto-publisher' ); ?></button>
                        </td>
                    </tr>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── Tab: LinkedIn ─────────────────────────────────────────────────────────

    private function tab_linkedin( $li_conn, $settings ) {
        $connected = ! empty( $li_conn['profile'] );
        $profile   = $li_conn['profile'] ?? [];
        $orgs      = $li_conn['orgs']    ?? [];
        $sel_acc   = $settings['li_account_id'] ?? 'profile';
        ?>
        <div class="sap-card">
            <h2><?php esc_html_e( 'LinkedIn Connection', 'social-auto-publisher' ); ?></h2>

            <?php if ( $connected ) : ?>
                <div class="sap-connected-badge">
                    <?php if ( ! empty( $profile['picture'] ) ) : ?>
                        <img src="<?php echo esc_url( $profile['picture'] ); ?>" width="32" height="32" class="sap-avatar">
                    <?php endif; ?>
                    <span class="sap-dot sap-dot--green"></span>
                    <?php echo esc_html( sprintf( __( 'Connected as: %s', 'social-auto-publisher' ), $profile['name'] ?? '' ) ); ?>
                    <button class="button button-small sap-disconnect" data-platform="linkedin"><?php esc_html_e( 'Disconnect', 'social-auto-publisher' ); ?></button>
                </div>

                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e( 'Post As', 'social-auto-publisher' ); ?></th>
                        <td>
                            <select id="sap-li-account">
                                <option value="profile" <?php selected( $sel_acc, 'profile' ); ?>>
                                    <?php echo esc_html( $profile['name'] ?? 'Personal Profile' ); ?> (Personal)
                                </option>
                                <?php foreach ( $orgs as $org ) : ?>
                                    <option value="<?php echo esc_attr( $org['id'] ); ?>" <?php selected( $sel_acc, $org['id'] ); ?>>
                                        <?php echo esc_html( $org['name'] ); ?> (Page)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button class="button" id="sap-save-li-account"><?php esc_html_e( 'Save', 'social-auto-publisher' ); ?></button>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Token Status', 'social-auto-publisher' ); ?></th>
                        <td>
                            <button class="button" id="sap-test-linkedin"><?php esc_html_e( 'Test Connection', 'social-auto-publisher' ); ?></button>
                            <span id="sap-li-test-result" class="sap-status"></span>
                            <button class="button" id="sap-refresh-linkedin"><?php esc_html_e( 'Refresh Token', 'social-auto-publisher' ); ?></button>
                        </td>
                    </tr>
                </table>

            <?php else : ?>
                <p><?php esc_html_e( 'Not connected. Click below to connect your LinkedIn account.', 'social-auto-publisher' ); ?></p>
                <button class="button button-primary sap-connect-btn" data-platform="linkedin">
                    <?php esc_html_e( 'Connect LinkedIn Account', 'social-auto-publisher' ); ?>
                </button>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── Tab: General ──────────────────────────────────────────────────────────

    private function tab_general( $settings ) {
        $defaults = [
            'enable_facebook'  => 1,
            'enable_instagram' => 1,
            'enable_linkedin'  => 1,
            'post_delay'       => 0,
            'caption_sentences'=> 3,
            'image_mode'       => 'featured',
            'image_count'      => 3,
            'hashtags'         => '',
            'enable_meta_box'  => 1,
        ];
        $s = wp_parse_args( $settings, $defaults );
        ?>
        <div class="sap-card">
            <h2><?php esc_html_e( 'General Settings', 'social-auto-publisher' ); ?></h2>
            <form id="sap-general-form">
                <?php wp_nonce_field( 'sap_nonce', 'sap_nonce_field' ); ?>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e( 'Enable Platforms', 'social-auto-publisher' ); ?></th>
                        <td>
                            <label><input type="checkbox" name="enable_facebook"  value="1" <?php checked( $s['enable_facebook'] ); ?>> Facebook</label><br>
                            <label><input type="checkbox" name="enable_instagram" value="1" <?php checked( $s['enable_instagram'] ); ?>> Instagram</label><br>
                            <label><input type="checkbox" name="enable_linkedin"  value="1" <?php checked( $s['enable_linkedin'] ); ?>> LinkedIn</label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Post Delay (minutes)', 'social-auto-publisher' ); ?></th>
                        <td>
                            <input type="number" name="post_delay" value="<?php echo esc_attr( $s['post_delay'] ); ?>" min="0" class="small-text">
                            <p class="description"><?php esc_html_e( '0 = immediate. Uses WP-Cron for delays.', 'social-auto-publisher' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Caption Sentences', 'social-auto-publisher' ); ?></th>
                        <td>
                            <input type="number" name="caption_sentences" value="<?php echo esc_attr( $s['caption_sentences'] ); ?>" min="1" max="20" class="small-text">
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Images to Include', 'social-auto-publisher' ); ?></th>
                        <td>
                            <select name="image_mode">
                                <option value="featured" <?php selected( $s['image_mode'], 'featured' ); ?>><?php esc_html_e( 'Featured image only', 'social-auto-publisher' ); ?></option>
                                <option value="all"      <?php selected( $s['image_mode'], 'all' ); ?>>     <?php esc_html_e( 'All images', 'social-auto-publisher' ); ?></option>
                                <option value="first_n"  <?php selected( $s['image_mode'], 'first_n' ); ?>><?php esc_html_e( 'First N images', 'social-auto-publisher' ); ?></option>
                            </select>
                            <input type="number" name="image_count" value="<?php echo esc_attr( $s['image_count'] ); ?>" min="1" max="10" class="small-text" id="sap-image-count">
                            <span id="sap-image-count-label"><?php esc_html_e( 'images', 'social-auto-publisher' ); ?></span>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Hashtags', 'social-auto-publisher' ); ?></th>
                        <td>
                            <textarea name="hashtags" rows="3" class="large-text"><?php echo esc_textarea( $s['hashtags'] ); ?></textarea>
                            <p class="description"><?php esc_html_e( 'Space or comma-separated. Appended to every post.', 'social-auto-publisher' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Per-Post Meta Box', 'social-auto-publisher' ); ?></th>
                        <td>
                            <label><input type="checkbox" name="enable_meta_box" value="1" <?php checked( $s['enable_meta_box'] ); ?>>
                            <?php esc_html_e( 'Show per-post override meta box', 'social-auto-publisher' ); ?></label>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <button type="submit" class="button button-primary" id="sap-save-general">
                        <?php esc_html_e( 'Save Settings', 'social-auto-publisher' ); ?>
                    </button>
                    <span id="sap-save-result" class="sap-status"></span>
                </p>
            </form>
        </div>
        <?php
    }

    // ── Tab: Logs ─────────────────────────────────────────────────────────────

    private function tab_logs() {
        ?>
        <div class="sap-card">
            <h2><?php esc_html_e( 'Publish Logs', 'social-auto-publisher' ); ?></h2>

            <div class="sap-logs-filter">
                <select id="sap-log-platform">
                    <option value=""><?php esc_html_e( 'All platforms', 'social-auto-publisher' ); ?></option>
                    <option value="facebook">Facebook</option>
                    <option value="instagram">Instagram</option>
                    <option value="linkedin">LinkedIn</option>
                </select>
                <select id="sap-log-status">
                    <option value=""><?php esc_html_e( 'All statuses', 'social-auto-publisher' ); ?></option>
                    <option value="success"><?php esc_html_e( 'Success', 'social-auto-publisher' ); ?></option>
                    <option value="error"><?php esc_html_e( 'Error', 'social-auto-publisher' ); ?></option>
                </select>
                <button class="button" id="sap-filter-logs"><?php esc_html_e( 'Filter', 'social-auto-publisher' ); ?></button>
                <button class="button button-link-delete" id="sap-clear-logs"><?php esc_html_e( 'Clear All Logs', 'social-auto-publisher' ); ?></button>
            </div>

            <div id="sap-logs-table-wrap">
                <table class="wp-list-table widefat fixed striped sap-logs-table">
                    <thead>
                        <tr>
                            <th><?php esc_html_e( 'Post', 'social-auto-publisher' ); ?></th>
                            <th><?php esc_html_e( 'Platform', 'social-auto-publisher' ); ?></th>
                            <th><?php esc_html_e( 'Status', 'social-auto-publisher' ); ?></th>
                            <th><?php esc_html_e( 'Message', 'social-auto-publisher' ); ?></th>
                            <th><?php esc_html_e( 'Date', 'social-auto-publisher' ); ?></th>
                        </tr>
                    </thead>
                    <tbody id="sap-logs-body">
                        <tr><td colspan="5"><?php esc_html_e( 'Loading…', 'social-auto-publisher' ); ?></td></tr>
                    </tbody>
                </table>
                <div id="sap-logs-pagination" class="tablenav bottom"></div>
            </div>
        </div>
        <?php
    }

    // ── AJAX handlers ─────────────────────────────────────────────────────────

    public function ajax_save_settings() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $raw = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $data = json_decode( $raw, true ) ?: [];

        $settings = [
            'enable_facebook'   => ! empty( $data['enable_facebook'] ),
            'enable_instagram'  => ! empty( $data['enable_instagram'] ),
            'enable_linkedin'   => ! empty( $data['enable_linkedin'] ),
            'post_delay'        => absint( $data['post_delay'] ?? 0 ),
            'caption_sentences' => absint( $data['caption_sentences'] ?? 3 ),
            'image_mode'        => sanitize_key( $data['image_mode'] ?? 'featured' ),
            'image_count'       => absint( $data['image_count'] ?? 3 ),
            'hashtags'          => sanitize_textarea_field( $data['hashtags'] ?? '' ),
            'enable_meta_box'   => ! empty( $data['enable_meta_box'] ),
            'fb_page_id'        => sanitize_text_field( $data['fb_page_id'] ?? '' ),
            'ig_account_id'     => sanitize_text_field( $data['ig_account_id'] ?? '' ),
            'li_account_id'     => sanitize_text_field( $data['li_account_id'] ?? '' ),
        ];

        update_option( 'sap_settings', $settings );
        wp_send_json_success( [ 'settings' => $settings ] );
    }

    public function ajax_test_relay() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $relay_url = isset( $_POST['relay_url'] ) ? esc_url_raw( wp_unslash( $_POST['relay_url'] ) ) : '';
        if ( ! $relay_url ) wp_send_json_error( 'No URL' );

        $relay = new SAP_Relay( $relay_url );
        $ok    = $relay->health();

        if ( is_wp_error( $ok ) ) {
            wp_send_json_error( $ok->get_error_message() );
        }
        wp_send_json_success( [ 'ok' => (bool) $ok ] );
    }

    public function ajax_register_site() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $relay_url = isset( $_POST['relay_url'] ) ? esc_url_raw( wp_unslash( $_POST['relay_url'] ) ) : '';
        if ( ! $relay_url ) wp_send_json_error( 'No relay URL provided' );

        update_option( 'sap_relay_url', $relay_url );

        $relay = new SAP_Relay( $relay_url );
        $token = $relay->register_site();

        if ( is_wp_error( $token ) ) {
            wp_send_json_error( $token->get_error_message() );
        }

        update_option( 'sap_site_token', $token );
        wp_send_json_success( [ 'site_token' => $token ] );
    }

    public function ajax_connect_platform() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $platform = isset( $_POST['platform'] ) ? sanitize_key( $_POST['platform'] ) : '';
        if ( ! in_array( $platform, [ 'facebook', 'linkedin' ], true ) ) {
            wp_send_json_error( 'Invalid platform' );
        }

        $relay = new SAP_Relay();
        $nonce = wp_create_nonce( 'sap_connect_' . $platform );
        $url   = $relay->get_connect_url( $platform, $nonce );

        wp_send_json_success( [ 'popup_url' => $url ] );
    }

    public function ajax_disconnect() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $platform = isset( $_POST['platform'] ) ? sanitize_key( $_POST['platform'] ) : '';
        if ( $platform === 'facebook' ) {
            delete_option( 'sap_fb_connection' );
        } elseif ( $platform === 'linkedin' ) {
            delete_option( 'sap_li_connection' );
        } else {
            wp_send_json_error( 'Unknown platform' );
        }

        wp_send_json_success();
    }

    public function ajax_test_platform() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $platform = isset( $_POST['platform'] ) ? sanitize_key( $_POST['platform'] ) : '';
        $relay    = new SAP_Relay();
        $result   = $relay->test_platform( $platform );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
        wp_send_json_success( $result );
    }

    public function ajax_clear_logs() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );
        SAP_Logger::clear();
        wp_send_json_success();
    }

    public function ajax_get_logs() {
        check_ajax_referer( 'sap_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden', 403 );

        $platform = isset( $_POST['platform'] ) ? sanitize_key( $_POST['platform'] ) : '';
        $status   = isset( $_POST['status'] )   ? sanitize_key( $_POST['status'] )   : '';
        $page     = isset( $_POST['paged'] )     ? absint( $_POST['paged'] )          : 1;

        $data = SAP_Logger::get_logs( compact( 'platform', 'status', 'page' ) );
        wp_send_json_success( $data );
    }
}
