'use strict';

const express = require('express');
const { v4: uuidv4 } = require('uuid');
const db = require('../db/database');

const router = express.Router();

// POST /register  { site_url }
router.post('/', (req, res) => {
  const { site_url } = req.body || {};
  if (!site_url) {
    return res.status(400).json({ error: 'site_url is required' });
  }

  let siteUrl;
  try {
    siteUrl = new URL(site_url).origin; // normalise
  } catch {
    return res.status(400).json({ error: 'Invalid site_url' });
  }

  // Re-use existing token if the site already registered
  const existing = db.getSiteByUrl(siteUrl);
  if (existing) {
    return res.json({ site_token: existing.site_token, registered: false });
  }

  const siteToken = uuidv4();
  db.registerSite(siteUrl, siteToken);

  return res.status(201).json({ site_token: siteToken, registered: true });
});

// DELETE /register  { site_token }  (unregister / plugin uninstall)
router.delete('/', (req, res) => {
  const { site_token } = req.body || {};
  if (!site_token) return res.status(400).json({ error: 'site_token is required' });

  const site = db.getSiteByToken(site_token);
  if (!site) return res.status(404).json({ error: 'Unknown site_token' });

  db.deleteSite(site_token);
  return res.json({ success: true });
});

module.exports = router;
