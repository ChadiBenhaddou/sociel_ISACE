'use strict';

const express = require('express');
const db      = require('../db/database');
const { decrypt, encrypt } = require('../services/crypto');
const li      = require('../services/linkedin');

const router = express.Router();

function getSiteOrFail(req, res) {
  const token = req.headers['x-site-token'];
  if (!token) { res.status(401).json({ error: 'Missing X-Site-Token' }); return null; }
  const site = db.getSiteByToken(token);
  if (!site)  { res.status(403).json({ error: 'Unknown site token' }); return null; }
  return site;
}

// POST /refresh/linkedin
router.post('/linkedin', async (req, res) => {
  const site = getSiteOrFail(req, res);
  if (!site) return;

  const conn = db.getConnection(site.site_token, 'linkedin');
  if (!conn) return res.status(400).json({ error: 'LinkedIn not connected' });

  let data;
  try { data = decrypt(conn.encrypted_data, site.site_url); } catch {
    return res.status(500).json({ error: 'Decrypt failed' });
  }

  if (!data.refresh_token) {
    return res.status(400).json({ error: 'No refresh token available — user must reconnect' });
  }

  try {
    const refreshed   = await li.refreshAccessToken(data.refresh_token);
    const newData     = { ...data, access_token: refreshed.access_token, refresh_token: refreshed.refresh_token };
    const newEncrypted = encrypt(newData, site.site_url);
    const newExpiry   = Math.floor(Date.now() / 1000) + refreshed.expires_in;
    db.upsertConnection(site.site_token, 'linkedin', newEncrypted, newExpiry);
    return res.json({ success: true, expires_at: newExpiry });
  } catch (err) {
    return res.status(500).json({ error: err.message });
  }
});

// POST /refresh/facebook  (Facebook long-lived tokens last 60 days — no refresh token; just trigger reconnect)
router.post('/facebook', (req, res) => {
  return res.status(400).json({ error: 'Facebook tokens cannot be refreshed automatically. Please reconnect.' });
});

// GET /test/:platform
router.get('/test/:platform', async (req, res) => {
  const { platform } = req.params;
  const token = req.headers['x-site-token'];
  if (!token) return res.status(401).json({ error: 'Missing X-Site-Token' });

  const site = db.getSiteByToken(token);
  if (!site) return res.status(403).json({ error: 'Unknown site token' });

  const dbPlatform = platform === 'instagram' ? 'facebook' : platform;
  const conn = db.getConnection(site.site_token, dbPlatform);
  if (!conn) return res.status(400).json({ connected: false, error: `${platform} not connected` });

  let data;
  try { data = decrypt(conn.encrypted_data, site.site_url); } catch {
    return res.status(500).json({ error: 'Decrypt failed' });
  }

  try {
    if (platform === 'facebook') {
      const fb   = require('../services/facebook');
      const page = data.pages?.[0];
      if (!page) return res.json({ connected: true, profile: data.profile, pages: [] });
      const info = await fb.testPageConnection(page.id, page.access_token);
      return res.json({ connected: true, profile: data.profile, pages: data.pages, page_info: info });
    }

    if (platform === 'instagram') {
      const page = data.pages?.find(p => p.instagram);
      if (!page?.instagram) return res.json({ connected: false, error: 'No Instagram account linked' });
      return res.json({ connected: true, instagram: page.instagram });
    }

    if (platform === 'linkedin') {
      const li2 = require('../services/linkedin');
      const profile = await li2.testConnection(data.access_token);
      return res.json({ connected: true, profile, orgs: data.orgs, expires_at: conn.expires_at });
    }

    return res.status(400).json({ error: 'Unknown platform' });
  } catch (err) {
    return res.json({ connected: false, error: err.message });
  }
});

module.exports = router;
