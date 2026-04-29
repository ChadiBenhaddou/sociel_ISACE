'use strict';

const Database = require('better-sqlite3');
const path = require('path');
const fs = require('fs');

const DB_DIR = process.env.DB_PATH || path.join(__dirname, '..', 'data');
const DB_FILE = path.join(DB_DIR, 'relay.db');

if (!fs.existsSync(DB_DIR)) {
  fs.mkdirSync(DB_DIR, { recursive: true });
}

const db = new Database(DB_FILE);

db.pragma('journal_mode = WAL');
db.pragma('foreign_keys = ON');

db.exec(`
  CREATE TABLE IF NOT EXISTS sites (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    site_url    TEXT    NOT NULL UNIQUE,
    site_token  TEXT    NOT NULL UNIQUE,
    created_at  INTEGER NOT NULL DEFAULT (unixepoch())
  );

  CREATE TABLE IF NOT EXISTS connections (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    site_token      TEXT    NOT NULL,
    platform        TEXT    NOT NULL CHECK(platform IN ('facebook','linkedin')),
    encrypted_data  TEXT    NOT NULL,
    selected_account TEXT,
    expires_at      INTEGER,
    updated_at      INTEGER NOT NULL DEFAULT (unixepoch()),
    UNIQUE(site_token, platform)
  );

  CREATE TABLE IF NOT EXISTS post_log (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    site_token  TEXT    NOT NULL,
    platform    TEXT    NOT NULL,
    post_id     TEXT,
    status      TEXT    NOT NULL,
    message     TEXT,
    created_at  INTEGER NOT NULL DEFAULT (unixepoch())
  );
`);

// ── Sites ────────────────────────────────────────────────────────────────────

function registerSite(siteUrl, siteToken) {
  const stmt = db.prepare(
    `INSERT INTO sites (site_url, site_token)
     VALUES (?, ?)
     ON CONFLICT(site_url) DO UPDATE SET site_token = excluded.site_token`
  );
  return stmt.run(siteUrl, siteToken);
}

function getSiteByToken(token) {
  return db.prepare('SELECT * FROM sites WHERE site_token = ?').get(token);
}

function getSiteByUrl(url) {
  return db.prepare('SELECT * FROM sites WHERE site_url = ?').get(url);
}

function deleteSite(token) {
  db.prepare('DELETE FROM connections WHERE site_token = ?').run(token);
  return db.prepare('DELETE FROM sites WHERE site_token = ?').run(token);
}

// ── Connections ──────────────────────────────────────────────────────────────

function upsertConnection(siteToken, platform, encryptedData, expiresAt = null) {
  return db.prepare(`
    INSERT INTO connections (site_token, platform, encrypted_data, expires_at, updated_at)
    VALUES (?, ?, ?, ?, unixepoch())
    ON CONFLICT(site_token, platform)
    DO UPDATE SET encrypted_data = excluded.encrypted_data,
                  expires_at     = excluded.expires_at,
                  updated_at     = unixepoch()
  `).run(siteToken, platform, encryptedData, expiresAt);
}

function getConnection(siteToken, platform) {
  return db.prepare(
    'SELECT * FROM connections WHERE site_token = ? AND platform = ?'
  ).get(siteToken, platform);
}

function setSelectedAccount(siteToken, platform, accountId) {
  return db.prepare(
    `UPDATE connections SET selected_account = ? WHERE site_token = ? AND platform = ?`
  ).run(accountId, siteToken, platform);
}

function deleteConnection(siteToken, platform) {
  return db.prepare(
    'DELETE FROM connections WHERE site_token = ? AND platform = ?'
  ).run(siteToken, platform);
}

// ── Post log ─────────────────────────────────────────────────────────────────

function logPost(siteToken, platform, postId, status, message) {
  return db.prepare(
    `INSERT INTO post_log (site_token, platform, post_id, status, message)
     VALUES (?, ?, ?, ?, ?)`
  ).run(siteToken, platform, postId, status, message);
}

module.exports = {
  registerSite,
  getSiteByToken,
  getSiteByUrl,
  deleteSite,
  upsertConnection,
  getConnection,
  setSelectedAccount,
  deleteConnection,
  logPost,
};
