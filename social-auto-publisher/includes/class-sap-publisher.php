<?php
defined( 'ABSPATH' ) || exit;

class SAP_Publisher {

    public function init() {
        add_action( 'publish_post',       [ $this, 'on_publish' ], 10, 2 );
        add_action( 'sap_publish_event',  [ $this, 'do_publish' ], 10, 2 );
    }

    // ── Hook: post published ──────────────────────────────────────────────────

    public function on_publish( $post_id, $post ) {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;
        if ( get_post_meta( $post_id, '_sap_published', true ) ) return; // already pushed

        $settings = get_option( 'sap_settings', [] );
        $delay    = absint( $settings['post_delay'] ?? 0 );

        if ( $delay > 0 ) {
            wp_schedule_single_event( time() + $delay * 60, 'sap_publish_event', [ $post_id, $post->post_type ] );
            return;
        }

        $this->do_publish( $post_id, $post->post_type );
    }

    public function do_publish( $post_id, $post_type = 'post' ) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) return;
        if ( get_post_meta( $post_id, '_sap_published', true ) ) return;

        update_post_meta( $post_id, '_sap_published', '1' );

        $settings   = get_option( 'sap_settings', [] );
        $fb_conn    = get_option( 'sap_fb_connection', [] );
        $li_conn    = get_option( 'sap_li_connection', [] );
        $relay      = new SAP_Relay();

        $caption    = $this->build_caption( $post, $settings );
        $image_urls = $this->collect_images( $post, $settings );
        $link       = get_permalink( $post_id );

        // Per-post overrides
        $meta_caption = get_post_meta( $post_id, '_sap_caption', true );
        if ( $meta_caption ) $caption = $meta_caption;

        $post_to_fb = get_post_meta( $post_id, '_sap_post_fb', true );
        $post_to_ig = get_post_meta( $post_id, '_sap_post_ig', true );
        $post_to_li = get_post_meta( $post_id, '_sap_post_li', true );

        // Facebook
        if ( ! empty( $settings['enable_facebook'] ) && ! empty( $fb_conn ) && $post_to_fb !== '0' ) {
            $payload = [
                'caption'             => $caption,
                'image_urls'          => $image_urls,
                'link'                => $link,
                'selected_account_id' => $settings['fb_page_id'] ?? '',
            ];
            $result = $relay->send_post( 'facebook', $payload );
            $status = ( ! is_wp_error( $result ) && ! empty( $result['success'] ) ) ? 'success' : 'error';
            $msg    = is_wp_error( $result ) ? $result->get_error_message() : ( $result['error'] ?? ( $result['post_id'] ?? '' ) );
            SAP_Logger::add( $post_id, $post->post_title, 'facebook', $status, $msg );
        }

        // Instagram
        if ( ! empty( $settings['enable_instagram'] ) && ! empty( $fb_conn ) && $post_to_ig !== '0' && ! empty( $image_urls ) ) {
            $payload = [
                'caption'             => $caption,
                'image_urls'          => $image_urls,
                'link'                => $link,
                'selected_account_id' => $settings['ig_account_id'] ?? '',
                'facebook_page_id'    => $settings['fb_page_id'] ?? '',
            ];
            $result = $relay->send_post( 'instagram', $payload );
            $status = ( ! is_wp_error( $result ) && ! empty( $result['success'] ) ) ? 'success' : 'error';
            $msg    = is_wp_error( $result ) ? $result->get_error_message() : ( $result['error'] ?? ( $result['post_id'] ?? '' ) );
            SAP_Logger::add( $post_id, $post->post_title, 'instagram', $status, $msg );
        }

        // LinkedIn
        if ( ! empty( $settings['enable_linkedin'] ) && ! empty( $li_conn ) && $post_to_li !== '0' ) {
            $payload = [
                'caption'             => $caption,
                'image_urls'          => $image_urls,
                'link'                => $link,
                'selected_account_id' => $settings['li_account_id'] ?? '',
            ];
            $result = $relay->send_post( 'linkedin', $payload );
            $status = ( ! is_wp_error( $result ) && ! empty( $result['success'] ) ) ? 'success' : 'error';
            $msg    = is_wp_error( $result ) ? $result->get_error_message() : ( $result['error'] ?? ( $result['post_id'] ?? '' ) );
            SAP_Logger::add( $post_id, $post->post_title, 'linkedin', $status, $msg );
        }
    }

    // ── Caption builder ───────────────────────────────────────────────────────

    private function build_caption( $post, $settings ) {
        $n_sentences = absint( $settings['caption_sentences'] ?? 3 );
        $hashtags    = sanitize_textarea_field( $settings['hashtags'] ?? '' );

        $text = wp_strip_all_tags( $post->post_content );
        $text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
        $text = preg_replace( '/\s+/', ' ', $text );
        $text = trim( $text );

        if ( $n_sentences > 0 ) {
            // Split on sentence-ending punctuation
            preg_match_all( '/[^.!?]*[.!?]+/', $text, $matches );
            $sentences = $matches[0] ?? [];
            $text      = implode( ' ', array_slice( $sentences, 0, $n_sentences ) );
            if ( ! $text ) {
                // Fallback: trim to 280 chars
                $text = mb_substr( wp_strip_all_tags( $post->post_content ), 0, 280 );
            }
        }

        if ( $hashtags ) {
            $tags = array_map( function( $t ) {
                $t = trim( $t );
                return $t ? ( $t[0] === '#' ? $t : '#' . $t ) : '';
            }, preg_split( '/[\s,]+/', $hashtags ) );
            $text .= "\n\n" . implode( ' ', array_filter( $tags ) );
        }

        return $text;
    }

    // ── Image collector ───────────────────────────────────────────────────────

    private function collect_images( $post, $settings ) {
        $mode = $settings['image_mode'] ?? 'featured';
        $urls = [];

        if ( in_array( $mode, [ 'featured', 'all', 'first_n' ], true ) ) {
            $thumb_id = get_post_thumbnail_id( $post->ID );
            if ( $thumb_id ) {
                $src = wp_get_attachment_image_url( $thumb_id, 'full' );
                if ( $src ) $urls[] = $src;
            }
        }

        if ( $mode === 'all' || $mode === 'first_n' ) {
            preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $post->post_content, $m );
            foreach ( $m[1] as $src ) {
                if ( ! in_array( $src, $urls, true ) ) {
                    $urls[] = $src;
                }
            }
        }

        if ( $mode === 'first_n' ) {
            $n    = absint( $settings['image_count'] ?? 3 );
            $urls = array_slice( $urls, 0, $n );
        }

        return array_values( $urls );
    }
}
