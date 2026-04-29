/* global SAP, jQuery */
( function( $ ) {
    'use strict';

    var oauthPopup = null;
    var currentPage = 1;

    // ── AJAX helper ──────────────────────────────────────────────────────────

    function sapAjax( action, data, done, fail ) {
        $.post( SAP.ajax_url, $.extend( { action: action, nonce: SAP.nonce }, data ) )
            .done( function( res ) {
                if ( res.success ) { done && done( res.data ); }
                else { fail && fail( res.data || 'Unknown error' ); }
            } )
            .fail( function( _, __, err ) { fail && fail( err ); } );
    }

    // ── Setup tab: save relay URL & register ─────────────────────────────────

    $( '#sap-save-relay-url' ).on( 'click', function() {
        var url = $( '#sap-relay-url' ).val().trim();
        if ( ! url ) { setStatus( '#sap-relay-status', 'Enter a URL first', 'error' ); return; }

        var $btn = $( this ).text( 'Saving…' ).prop( 'disabled', true );
        sapAjax( 'sap_register_site', { relay_url: url },
            function( data ) {
                setStatus( '#sap-relay-status', '✓ Registered. Token: ' + data.site_token, 'success' );
                $( '#sap-site-token' ).text( data.site_token );
                SAP.relay_url   = url;
                SAP.site_token  = data.site_token;
                $btn.text( 'Save & Register' ).prop( 'disabled', false );
            },
            function( err ) {
                setStatus( '#sap-relay-status', '✗ ' + err, 'error' );
                $btn.text( 'Save & Register' ).prop( 'disabled', false );
            }
        );
    } );

    // ── Setup tab: test relay ────────────────────────────────────────────────

    $( '#sap-test-relay' ).on( 'click', function() {
        var url = $( '#sap-relay-url' ).val().trim() || SAP.relay_url;
        if ( ! url ) { setStatus( '#sap-relay-test-result', 'No URL set', 'error' ); return; }

        $( this ).text( SAP.i18n.testing ).prop( 'disabled', true );
        var $btn = $( this );
        sapAjax( 'sap_test_relay', { relay_url: url },
            function() {
                setStatus( '#sap-relay-test-result', '✓ Relay is reachable', 'success' );
                $btn.text( 'Test Connection' ).prop( 'disabled', false );
            },
            function( err ) {
                setStatus( '#sap-relay-test-result', '✗ ' + err, 'error' );
                $btn.text( 'Test Connection' ).prop( 'disabled', false );
            }
        );
    } );

    // ── OAuth connect popup ──────────────────────────────────────────────────

    $( document ).on( 'click', '.sap-connect-btn', function() {
        var platform = $( this ).data( 'platform' );
        var $btn = $( this ).text( SAP.i18n.connecting ).addClass( 'sap-connecting' );

        sapAjax( 'sap_connect_platform', { platform: platform },
            function( data ) {
                var w = 600, h = 700;
                var left = Math.round( ( screen.width  - w ) / 2 );
                var top  = Math.round( ( screen.height - h ) / 2 );
                oauthPopup = window.open(
                    data.popup_url,
                    'sap_oauth_' + platform,
                    'width=' + w + ',height=' + h + ',left=' + left + ',top=' + top + ',scrollbars=yes'
                );

                // Poll for popup close
                var timer = setInterval( function() {
                    if ( ! oauthPopup || oauthPopup.closed ) {
                        clearInterval( timer );
                        $btn.text( 'Connect ' + capitalize( platform ) + ' Account' ).removeClass( 'sap-connecting' );
                        // Reload to show updated connection status
                        window.location.reload();
                    }
                }, 700 );
            },
            function( err ) {
                alert( 'Error: ' + err );
                $btn.text( 'Connect ' + capitalize( platform ) + ' Account' ).removeClass( 'sap-connecting' );
            }
        );
    } );

    // ── Disconnect ───────────────────────────────────────────────────────────

    $( document ).on( 'click', '.sap-disconnect', function() {
        var platform = $( this ).data( 'platform' );
        if ( ! confirm( 'Disconnect ' + platform + '?' ) ) return;
        sapAjax( 'sap_disconnect', { platform: platform },
            function() { window.location.reload(); },
            function( err ) { alert( err ); }
        );
    } );

    // ── Save Facebook Page selection ─────────────────────────────────────────

    $( '#sap-save-fb-page' ).on( 'click', function() {
        var pageId = $( '#sap-fb-page' ).val();
        var s = $.extend( {}, SAP.settings, { fb_page_id: pageId } );
        saveSettings( s, $( this ) );
    } );

    // ── Save Instagram account ────────────────────────────────────────────────

    $( '#sap-save-ig-account' ).on( 'click', function() {
        var accountId = $( '#sap-ig-account' ).val();
        var s = $.extend( {}, SAP.settings, { ig_account_id: accountId } );
        saveSettings( s, $( this ) );
    } );

    // ── Save LinkedIn account ─────────────────────────────────────────────────

    $( '#sap-save-li-account' ).on( 'click', function() {
        var accountId = $( '#sap-li-account' ).val();
        var s = $.extend( {}, SAP.settings, { li_account_id: accountId } );
        saveSettings( s, $( this ) );
    } );

    // ── Test LinkedIn ────────────────────────────────────────────────────────

    $( '#sap-test-linkedin' ).on( 'click', function() {
        var $btn = $( this ).text( SAP.i18n.testing ).prop( 'disabled', true );
        sapAjax( 'sap_test_platform', { platform: 'linkedin' },
            function( data ) {
                var msg = data.connected ? '✓ Connected as: ' + ( data.profile && data.profile.name ) : '✗ Not connected';
                setStatus( '#sap-li-test-result', msg, data.connected ? 'success' : 'error' );
                $btn.text( 'Test Connection' ).prop( 'disabled', false );
            },
            function( err ) {
                setStatus( '#sap-li-test-result', '✗ ' + err, 'error' );
                $btn.text( 'Test Connection' ).prop( 'disabled', false );
            }
        );
    } );

    // ── Refresh LinkedIn token ────────────────────────────────────────────────

    $( '#sap-refresh-linkedin' ).on( 'click', function() {
        var $btn = $( this ).text( 'Refreshing…' ).prop( 'disabled', true );
        sapAjax( 'sap_refresh_token', { platform: 'linkedin' },
            function() {
                setStatus( '#sap-li-test-result', '✓ Token refreshed', 'success' );
                $btn.text( 'Refresh Token' ).prop( 'disabled', false );
            },
            function( err ) {
                setStatus( '#sap-li-test-result', '✗ ' + err, 'error' );
                $btn.text( 'Refresh Token' ).prop( 'disabled', false );
            }
        );
    } );

    // ── General settings form ─────────────────────────────────────────────────

    $( '#sap-general-form' ).on( 'submit', function( e ) {
        e.preventDefault();
        var $btn = $( '#sap-save-general' ).text( SAP.i18n.saving ).prop( 'disabled', true );

        var s = {
            enable_facebook:   $( '[name=enable_facebook]' ).is( ':checked' )  ? 1 : 0,
            enable_instagram:  $( '[name=enable_instagram]' ).is( ':checked' ) ? 1 : 0,
            enable_linkedin:   $( '[name=enable_linkedin]' ).is( ':checked' )  ? 1 : 0,
            post_delay:        parseInt( $( '[name=post_delay]' ).val(), 10 )  || 0,
            caption_sentences: parseInt( $( '[name=caption_sentences]' ).val(), 10 ) || 3,
            image_mode:        $( '[name=image_mode]' ).val(),
            image_count:       parseInt( $( '[name=image_count]' ).val(), 10 ) || 3,
            hashtags:          $( '[name=hashtags]' ).val(),
            enable_meta_box:   $( '[name=enable_meta_box]' ).is( ':checked' )  ? 1 : 0,
            fb_page_id:        SAP.settings.fb_page_id   || '',
            ig_account_id:     SAP.settings.ig_account_id || '',
            li_account_id:     SAP.settings.li_account_id || '',
        };

        saveSettings( s, $btn, '#sap-save-result' );
    } );

    // ── Toggle image count field ──────────────────────────────────────────────

    $( '[name=image_mode]' ).on( 'change', function() {
        var show = $( this ).val() === 'first_n';
        $( '#sap-image-count, #sap-image-count-label' ).toggle( show );
    } ).trigger( 'change' );

    // ── Logs tab ──────────────────────────────────────────────────────────────

    if ( $( '#sap-logs-body' ).length ) {
        loadLogs( 1 );
    }

    $( '#sap-filter-logs' ).on( 'click', function() {
        loadLogs( 1 );
    } );

    $( '#sap-clear-logs' ).on( 'click', function() {
        if ( ! confirm( 'Delete all logs?' ) ) return;
        sapAjax( 'sap_clear_logs', {},
            function() { loadLogs( 1 ); },
            function( err ) { alert( err ); }
        );
    } );

    $( document ).on( 'click', '.sap-log-page', function( e ) {
        e.preventDefault();
        loadLogs( parseInt( $( this ).data( 'page' ), 10 ) );
    } );

    function loadLogs( page ) {
        currentPage = page;
        var platform = $( '#sap-log-platform' ).val();
        var status   = $( '#sap-log-status' ).val();
        $( '#sap-logs-body' ).html( '<tr><td colspan="5">Loading…</td></tr>' );
        sapAjax( 'sap_get_logs', { platform: platform, status: status, paged: page },
            function( data ) { renderLogs( data.rows, data.total ); },
            function( err )  { $( '#sap-logs-body' ).html( '<tr><td colspan="5">Error: ' + escHtml( err ) + '</td></tr>' ); }
        );
    }

    function renderLogs( rows, total ) {
        if ( ! rows || ! rows.length ) {
            $( '#sap-logs-body' ).html( '<tr><td colspan="5">No logs found.</td></tr>' );
            $( '#sap-logs-pagination' ).empty();
            return;
        }
        var html = '';
        rows.forEach( function( r ) {
            var icon   = '<span class="sap-platform-icon ' + escHtml( r.platform ) + '">' + escHtml( r.platform ) + '</span>';
            var status = '<span class="status-' + escHtml( r.status ) + '">' + ( r.status === 'success' ? '✅' : '❌' ) + ' ' + escHtml( r.status ) + '</span>';
            html += '<tr>';
            html += '<td>' + escHtml( r.post_title || '#' + r.post_id ) + '</td>';
            html += '<td>' + icon + '</td>';
            html += '<td>' + status + '</td>';
            html += '<td>' + escHtml( r.message || '' ) + '</td>';
            html += '<td>' + escHtml( r.created_at || '' ) + '</td>';
            html += '</tr>';
        } );
        $( '#sap-logs-body' ).html( html );

        var perPage = 20;
        var pages   = Math.ceil( total / perPage );
        if ( pages <= 1 ) { $( '#sap-logs-pagination' ).empty(); return; }
        var pHtml = '<span class="page-numbers">';
        for ( var i = 1; i <= pages; i++ ) {
            if ( i === currentPage ) {
                pHtml += '<span class="current">' + i + '</span>';
            } else {
                pHtml += '<a href="#" class="sap-log-page" data-page="' + i + '">' + i + '</a>';
            }
        }
        pHtml += '</span> <span class="sap-log-count">(' + total + ' total)</span>';
        $( '#sap-logs-pagination' ).html( pHtml );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    function saveSettings( settings, $btn, statusSelector ) {
        var sel = statusSelector || '#sap-save-result';
        var origText = $btn.text();
        $btn.text( SAP.i18n.saving ).prop( 'disabled', true );
        sapAjax( 'sap_save_settings', { settings: JSON.stringify( settings ) },
            function( data ) {
                SAP.settings = data.settings;
                setStatus( sel, '✓ ' + SAP.i18n.saved, 'success' );
                $btn.text( origText ).prop( 'disabled', false );
            },
            function( err ) {
                setStatus( sel, '✗ ' + err, 'error' );
                $btn.text( origText ).prop( 'disabled', false );
            }
        );
    }

    function setStatus( selector, message, type ) {
        var $el = $( selector );
        $el.attr( 'class', 'sap-status ' + ( type || '' ) ).text( message );
        setTimeout( function() { $el.text( '' ).attr( 'class', 'sap-status' ); }, 4000 );
    }

    function capitalize( str ) {
        return str.charAt( 0 ).toUpperCase() + str.slice( 1 );
    }

    function escHtml( str ) {
        return String( str )
            .replace( /&/g, '&amp;' )
            .replace( /</g, '&lt;' )
            .replace( />/g, '&gt;' )
            .replace( /"/g, '&quot;' );
    }

} )( jQuery );
