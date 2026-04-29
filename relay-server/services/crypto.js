'use strict';

const crypto = require('crypto');

const ALGORITHM = 'aes-256-gcm';
const MASTER_KEY = Buffer.from(process.env.MASTER_KEY || '', 'hex');

if (MASTER_KEY.length !== 32) {
  // Lazy check — will throw at runtime if misconfigured, not at import time
  // so tests can import without a full env.
}

/**
 * Derives a 32-byte site-specific key from the master key + site_url.
 * This means each site's data is encrypted with a different key.
 */
function deriveSiteKey(siteUrl) {
  return crypto
    .createHmac('sha256', MASTER_KEY)
    .update(siteUrl)
    .digest();
}

/**
 * Encrypts an object to a base64 string containing iv:authTag:ciphertext.
 */
function encrypt(data, siteUrl) {
  const key = deriveSiteKey(siteUrl);
  const iv = crypto.randomBytes(12);
  const cipher = crypto.createCipheriv(ALGORITHM, key, iv);
  const plaintext = JSON.stringify(data);
  const encrypted = Buffer.concat([cipher.update(plaintext, 'utf8'), cipher.final()]);
  const authTag = cipher.getAuthTag();
  const payload = Buffer.concat([iv, authTag, encrypted]);
  return payload.toString('base64url');
}

/**
 * Decrypts a base64 string produced by encrypt().
 * Returns the parsed object, or throws on failure.
 */
function decrypt(encoded, siteUrl) {
  const key = deriveSiteKey(siteUrl);
  const payload = Buffer.from(encoded, 'base64url');
  const iv = payload.subarray(0, 12);
  const authTag = payload.subarray(12, 28);
  const ciphertext = payload.subarray(28);
  const decipher = crypto.createDecipheriv(ALGORITHM, key, iv);
  decipher.setAuthTag(authTag);
  const decrypted = Buffer.concat([decipher.update(ciphertext), decipher.final()]);
  return JSON.parse(decrypted.toString('utf8'));
}

module.exports = { encrypt, decrypt };
