<?php
defined( 'ABSPATH' ) || exit;

/**
 * All HTTP calls to the relay server live here.
 */
class SAP_Relay {

    private $relay_url;
    private $site_token;

    public function __construct( $relay_url = '', $site_token = '' ) {
        $this->relay_url  = untrailingslashit( $relay_url ?: get_option( 'sap_relay_url', '' ) );
        $this->site_token = $site_token ?: get_option( 'sap_site_token', '' );
    }

    // ── Registration ──────────────────────────────────────────────────────────

    public function register_site() {
        $response = $this->post( '/register', [ 'site_url' => home_url() ] );
        if ( is_wp_error( $response ) ) return $response;
        return $response['site_token'] ?? new WP_Error( 'sap_relay', 'No site_token in response' );
    }

    public function unregister_site() {
        return $this->delete( '/register', [ 'site_token' => $this->site_token ] );
    }

    // ── OAuth ─────────────────────────────────────────────────────────────────

    /**
     * Returns the URL that opens the OAuth popup for a given platform.
     */
    public function get_connect_url( $platform, $nonce ) {
        return add_query_arg(
            [
                'site_url' => rawurlencode( home_url() ),
                'state'    => $nonce,
            ],
            $this->relay_url . '/connect/' . $platform
        );
    }

    // ── Health check ──────────────────────────────────────────────────────────

    public function health() {
        $url      = $this->relay_url . '/health';
        $response = wp_remote_get( $url, [ 'timeout' => 8 ] );
        if ( is_wp_error( $response ) ) return $response;
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        return $body['status'] === 'ok';
    }

    // ── Test connection ───────────────────────────────────────────────────────

    public function test_platform( $platform ) {
        return $this->get_authed( '/test/' . $platform );
    }

    // ── Posting ───────────────────────────────────────────────────────────────

    /**
     * @param string $platform  'facebook' | 'instagram' | 'linkedin'
     * @param array  $payload   { caption, image_urls, link, selected_account_id, ... }
     * @return array|WP_Error
     */
    public function send_post( $platform, $payload ) {
        return $this->post_authed( '/post/' . $platform, $payload );
    }

    // ── Token refresh ─────────────────────────────────────────────────────────

    public function refresh_token( $platform ) {
        return $this->post_authed( '/refresh/' . $platform, [] );
    }

    // ── Disconnect ────────────────────────────────────────────────────────────

    public function disconnect( $platform ) {
        return $this->delete_authed( '/connections/' . $platform );
    }

    // ── Internal HTTP helpers ─────────────────────────────────────────────────

    private function post( $path, $body ) {
        $response = wp_remote_post(
            $this->relay_url . $path,
            [
                'timeout'     => 20,
                'headers'     => [ 'Content-Type' => 'application/json' ],
                'body'        => wp_json_encode( $body ),
                'data_format' => 'body',
            ]
        );
        return $this->parse_response( $response );
    }

    private function delete( $path, $body = [] ) {
        $response = wp_remote_request(
            $this->relay_url . $path,
            [
                'method'      => 'DELETE',
                'timeout'     => 15,
                'headers'     => [ 'Content-Type' => 'application/json' ],
                'body'        => wp_json_encode( $body ),
                'data_format' => 'body',
            ]
        );
        return $this->parse_response( $response );
    }

    private function get_authed( $path ) {
        $response = wp_remote_get(
            $this->relay_url . $path,
            [
                'timeout' => 15,
                'headers' => [
                    'X-Site-Token'  => $this->site_token,
                    'Content-Type'  => 'application/json',
                ],
            ]
        );
        return $this->parse_response( $response );
    }

    private function post_authed( $path, $body ) {
        $response = wp_remote_post(
            $this->relay_url . $path,
            [
                'timeout'     => 30,
                'headers'     => [
                    'X-Site-Token'  => $this->site_token,
                    'Content-Type'  => 'application/json',
                ],
                'body'        => wp_json_encode( $body ),
                'data_format' => 'body',
            ]
        );
        return $this->parse_response( $response );
    }

    private function delete_authed( $path ) {
        $response = wp_remote_request(
            $this->relay_url . $path,
            [
                'method'  => 'DELETE',
                'timeout' => 15,
                'headers' => [
                    'X-Site-Token' => $this->site_token,
                    'Content-Type' => 'application/json',
                ],
            ]
        );
        return $this->parse_response( $response );
    }

    private function parse_response( $response ) {
        if ( is_wp_error( $response ) ) return $response;
        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code >= 400 ) {
            $msg = $body['error'] ?? "HTTP {$code}";
            return new WP_Error( 'sap_relay_' . $code, $msg, $body );
        }
        return $body;
    }
}
