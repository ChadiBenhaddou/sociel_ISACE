'use strict';

const express = require('express');
const crypto  = require('crypto');
const db      = require('../db/database');
const { encrypt } = require('../services/crypto');
const fb      = require('../services/facebook');
const li      = require('../services/linkedin');

const router  = express.Router();
const RELAY_URL = process.env.RELAY_SERVER_URL;

const FB_SCOPES = [
  'pages_show_list',
  'pages_read_engagement',
  'pages_manage_posts',
  'instagram_basic',
  'instagram_content_publish',
  'public_profile',
].join(',');

const LI_SCOPES = ['openid', 'profile', 'w_member_social', 'r_organization_social', 'w_organization_social', 'rw_organization_admin'].join(' ');

// ── GET /connect/:platform?site_url=...&state=... ────────────────────────────
router.get('/:platform', (req, res) => {
  const { platform } = req.params;
  const { site_url, state } = req.query;

  if (!['facebook', 'linkedin'].includes(platform)) {
    return res.status(400).send('Unknown platform');
  }
  if (!site_url) return res.status(400).send('site_url is required');

  // Store state → site_url mapping in a temporary signed cookie / query param
  // We embed site_url directly in the state to avoid server-side session storage.
  const combined = Buffer.from(JSON.stringify({ site_url, nonce: state || crypto.randomBytes(8).toString('hex') })).toString('base64url');

  const callbackUri = `${RELAY_URL}/callback/${platform}`;

  if (platform === 'facebook') {
    const url = new URL('https://www.facebook.com/v19.0/dialog/oauth');
    url.searchParams.set('client_id',     process.env.FB_APP_ID);
    url.searchParams.set('redirect_uri',  callbackUri);
    url.searchParams.set('scope',         FB_SCOPES);
    url.searchParams.set('state',         combined);
    url.searchParams.set('response_type', 'code');
    return res.redirect(url.toString());
  }

  if (platform === 'linkedin') {
    const url = new URL('https://www.linkedin.com/oauth/v2/authorization');
    url.searchParams.set('response_type', 'code');
    url.searchParams.set('client_id',     process.env.LINKEDIN_CLIENT_ID);
    url.searchParams.set('redirect_uri',  callbackUri);
    url.searchParams.set('scope',         LI_SCOPES);
    url.searchParams.set('state',         combined);
    return res.redirect(url.toString());
  }
});

// ── GET /callback/:platform?code=...&state=... ───────────────────────────────
router.get('/:platform', async (req, res) => {
  // Note: this route is at /callback/:platform — see server.js mounting
  const { platform } = req.params;
  const { code, state, error } = req.query;

  let siteUrl, nonce;
  try {
    const parsed = JSON.parse(Buffer.from(state, 'base64url').toString());
    siteUrl = parsed.site_url;
    nonce   = parsed.nonce;
  } catch {
    return res.status(400).send('Invalid state parameter');
  }

  if (error) {
    return redirectWithError(res, siteUrl, platform, error);
  }
  if (!code) {
    return redirectWithError(res, siteUrl, platform, 'No code received');
  }

  const site = db.getSiteByUrl(new URL(siteUrl).origin);
  if (!site) {
    return redirectWithError(res, siteUrl, platform, 'Site not registered. Install the plugin first.');
  }

  try {
    let connectionData;
    let expiresAt = null;

    if (platform === 'facebook') {
      const callbackUri = `${RELAY_URL}/callback/facebook`;
      const { access_token, expires_in } = await fb.exchangeCodeForLongLivedToken(code, callbackUri);
      const profile = await fb.fetchUserProfile(access_token);
      const pages   = await fb.fetchPagesAndInstagram(access_token);

      expiresAt = expires_in ? Math.floor(Date.now() / 1000) + expires_in : null;
      connectionData = { user_token: access_token, profile, pages };
    } else {
      const callbackUri = `${RELAY_URL}/callback/linkedin`;
      const tokens  = await li.exchangeCode(code, callbackUri);
      const profile = await li.fetchProfile(tokens.access_token);
      const orgs    = await li.fetchOrganizations(tokens.access_token);

      expiresAt = tokens.expires_in ? Math.floor(Date.now() / 1000) + tokens.expires_in : null;
      connectionData = {
        access_token:  tokens.access_token,
        refresh_token: tokens.refresh_token,
        profile,
        orgs,
      };
    }

    const encrypted = encrypt(connectionData, site.site_url);
    db.upsertConnection(site.site_token, platform, encrypted, expiresAt);

    const payload = Buffer.from(JSON.stringify({
      platform,
      profile:   connectionData.profile,
      pages:     connectionData.pages || null,
      orgs:      connectionData.orgs  || null,
      encrypted, // sent back so WP can store it locally too if desired
    })).toString('base64url');

    const returnUrl = new URL(`${siteUrl}/wp-admin/admin.php`);
    returnUrl.searchParams.set('page',          'social-auto-publisher');
    returnUrl.searchParams.set('sap_connected', platform);
    returnUrl.searchParams.set('sap_nonce',     nonce);
    returnUrl.searchParams.set('payload',        payload);
    return res.redirect(returnUrl.toString());

  } catch (err) {
    console.error(`[${platform} callback]`, err);
    return redirectWithError(res, siteUrl, platform, err.message);
  }
});

function redirectWithError(res, siteUrl, platform, message) {
  const url = new URL(`${siteUrl}/wp-admin/admin.php`);
  url.searchParams.set('page',          'social-auto-publisher');
  url.searchParams.set('sap_error',     platform);
  url.searchParams.set('sap_message',   message);
  return res.redirect(url.toString());
}

module.exports = router;
