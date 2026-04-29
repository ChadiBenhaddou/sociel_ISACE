<?php
defined( 'ABSPATH' ) || exit;

class SAP_Meta_Box {

    public function init() {
        $settings = get_option( 'sap_settings', [] );
        if ( empty( $settings['enable_meta_box'] ) ) return;

        add_action( 'add_meta_boxes', [ $this, 'add' ] );
        add_action( 'save_post',      [ $this, 'save' ], 10, 2 );
    }

    public function add() {
        add_meta_box(
            'sap-meta-box',
            __( 'Social Auto Publisher', 'social-auto-publisher' ),
            [ $this, 'render' ],
            'post',
            'side',
            'default'
        );
    }

    public function render( $post ) {
        wp_nonce_field( 'sap_meta_box', 'sap_meta_box_nonce' );

        $post_fb  = get_post_meta( $post->ID, '_sap_post_fb', true );
        $post_ig  = get_post_meta( $post->ID, '_sap_post_ig', true );
        $post_li  = get_post_meta( $post->ID, '_sap_post_li', true );
        $caption  = get_post_meta( $post->ID, '_sap_caption', true );

        $fb_checked = $post_fb !== '0' ? 'checked' : '';
        $ig_checked = $post_ig !== '0' ? 'checked' : '';
        $li_checked = $post_li !== '0' ? 'checked' : '';
        ?>
        <p>
            <label>
                <input type="checkbox" name="sap_post_fb" value="1" <?php echo esc_attr( $fb_checked ); ?>>
                <?php esc_html_e( 'Post to Facebook', 'social-auto-publisher' ); ?>
            </label>
        </p>
        <p>
            <label>
                <input type="checkbox" name="sap_post_ig" value="1" <?php echo esc_attr( $ig_checked ); ?>>
                <?php esc_html_e( 'Post to Instagram', 'social-auto-publisher' ); ?>
            </label>
        </p>
        <p>
            <label>
                <input type="checkbox" name="sap_post_li" value="1" <?php echo esc_attr( $li_checked ); ?>>
                <?php esc_html_e( 'Post to LinkedIn', 'social-auto-publisher' ); ?>
            </label>
        </p>
        <p>
            <label for="sap_caption"><?php esc_html_e( 'Custom caption (optional):', 'social-auto-publisher' ); ?></label><br>
            <textarea name="sap_caption" id="sap_caption" rows="4" style="width:100%"><?php echo esc_textarea( $caption ); ?></textarea>
        </p>
        <?php
    }

    public function save( $post_id, $post ) {
        if ( ! isset( $_POST['sap_meta_box_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sap_meta_box_nonce'] ) ), 'sap_meta_box' ) ) return;
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;

        update_post_meta( $post_id, '_sap_post_fb', isset( $_POST['sap_post_fb'] ) ? '1' : '0' );
        update_post_meta( $post_id, '_sap_post_ig', isset( $_POST['sap_post_ig'] ) ? '1' : '0' );
        update_post_meta( $post_id, '_sap_post_li', isset( $_POST['sap_post_li'] ) ? '1' : '0' );
        update_post_meta( $post_id, '_sap_caption', sanitize_textarea_field( wp_unslash( $_POST['sap_caption'] ?? '' ) ) );
    }
}
