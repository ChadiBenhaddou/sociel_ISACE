'use strict';

const express = require('express');
const db      = require('../db/database');
const { decrypt } = require('../services/crypto');
const fb      = require('../services/facebook');
const li      = require('../services/linkedin');

const router = express.Router();

function getSiteOrFail(req, res) {
  const token = req.headers['x-site-token'];
  if (!token) {
    res.status(401).json({ error: 'Missing X-Site-Token header' });
    return null;
  }
  const site = db.getSiteByToken(token);
  if (!site) {
    res.status(403).json({ error: 'Unknown site token' });
    return null;
  }
  return site;
}

// POST /post/facebook
router.post('/facebook', async (req, res) => {
  const site = getSiteOrFail(req, res);
  if (!site) return;

  const { caption = '', image_urls = [], link = '', selected_account_id } = req.body;

  const conn = db.getConnection(site.site_token, 'facebook');
  if (!conn) return res.status(400).json({ error: 'Facebook not connected' });

  let data;
  try {
    data = decrypt(conn.encrypted_data, site.site_url);
  } catch {
    return res.status(500).json({ error: 'Failed to decrypt credentials' });
  }

  // Find the selected page
  const pageId = selected_account_id || conn.selected_account || data.pages?.[0]?.id;
  const page   = data.pages?.find(p => p.id === pageId);
  if (!page) return res.status(400).json({ error: 'No Facebook Page selected or found' });

  try {
    const result = await fb.postToPage(page.id, page.access_token, { caption, imageUrls: image_urls, link });
    db.logPost(site.site_token, 'facebook', result.post_id, 'success', 'Posted successfully');
    return res.json({ success: true, post_id: result.post_id });
  } catch (err) {
    db.logPost(site.site_token, 'facebook', null, 'error', err.message);
    return res.status(500).json({ success: false, error: err.message });
  }
});

// POST /post/instagram
router.post('/instagram', async (req, res) => {
  const site = getSiteOrFail(req, res);
  if (!site) return;

  const { caption = '', image_urls = [], link = '', selected_account_id, facebook_page_id } = req.body;

  const conn = db.getConnection(site.site_token, 'facebook');
  if (!conn) return res.status(400).json({ error: 'Facebook (required for Instagram) not connected' });

  let data;
  try {
    data = decrypt(conn.encrypted_data, site.site_url);
  } catch {
    return res.status(500).json({ error: 'Failed to decrypt credentials' });
  }

  // Find the page that has the Instagram account
  const pageId  = facebook_page_id || data.pages?.[0]?.id;
  const page    = data.pages?.find(p => p.id === pageId);
  const igAccId = selected_account_id || page?.instagram?.id;

  if (!page)    return res.status(400).json({ error: 'No Facebook Page found' });
  if (!igAccId) return res.status(400).json({ error: 'No Instagram Business account linked to this Page' });

  try {
    const result = await fb.postToInstagram(igAccId, page.access_token, { caption, imageUrls: image_urls, link });
    db.logPost(site.site_token, 'instagram', result.post_id, 'success', 'Posted successfully');
    return res.json({ success: true, post_id: result.post_id });
  } catch (err) {
    db.logPost(site.site_token, 'instagram', null, 'error', err.message);
    return res.status(500).json({ success: false, error: err.message });
  }
});

// POST /post/linkedin
router.post('/linkedin', async (req, res) => {
  const site = getSiteOrFail(req, res);
  if (!site) return;

  const { caption = '', image_urls = [], link = '', selected_account_id } = req.body;

  const conn = db.getConnection(site.site_token, 'linkedin');
  if (!conn) return res.status(400).json({ error: 'LinkedIn not connected' });

  let data;
  try {
    data = decrypt(conn.encrypted_data, site.site_url);
  } catch {
    return res.status(500).json({ error: 'Failed to decrypt credentials' });
  }

  // Determine author URN: personal profile or org
  let authorUrn;
  if (selected_account_id && selected_account_id !== 'profile') {
    authorUrn = selected_account_id; // e.g. "urn:li:organization:12345"
  } else {
    authorUrn = `urn:li:person:${data.profile.id}`;
  }

  let accessToken = data.access_token;

  // Auto-refresh if expired
  if (conn.expires_at && conn.expires_at - Math.floor(Date.now() / 1000) < 300) {
    try {
      const refreshed = await li.refreshAccessToken(data.refresh_token);
      accessToken = refreshed.access_token;
      const newData = { ...data, access_token: refreshed.access_token, refresh_token: refreshed.refresh_token };
      const { encrypt } = require('../services/crypto');
      const newEncrypted = encrypt(newData, site.site_url);
      const newExpiry = Math.floor(Date.now() / 1000) + refreshed.expires_in;
      db.upsertConnection(site.site_token, 'linkedin', newEncrypted, newExpiry);
    } catch (err) {
      return res.status(401).json({ error: 'LinkedIn token expired and refresh failed: ' + err.message });
    }
  }

  try {
    const result = await li.post(accessToken, authorUrn, { caption, imageUrls: image_urls, link });
    db.logPost(site.site_token, 'linkedin', result.post_id, 'success', 'Posted successfully');
    return res.json({ success: true, post_id: result.post_id });
  } catch (err) {
    db.logPost(site.site_token, 'linkedin', null, 'error', err.message);
    return res.status(500).json({ success: false, error: err.message });
  }
});

module.exports = router;
