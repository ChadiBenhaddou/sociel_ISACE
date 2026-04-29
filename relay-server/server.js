'use strict';

require('dotenv').config();

const express    = require('express');
const cors       = require('cors');

const registerRouter = require('./routes/register');
const authRouter     = require('./routes/auth');
const postRouter     = require('./routes/post');
const refreshRouter  = require('./routes/refresh');

const app  = express();
const PORT = process.env.PORT || 3000;

// ── Middleware ────────────────────────────────────────────────────────────────
app.use(cors({ origin: '*' }));
app.use(express.json({ limit: '2mb' }));
app.use(express.urlencoded({ extended: true }));

// ── Health ────────────────────────────────────────────────────────────────────
app.get('/health', (_req, res) => res.json({ status: 'ok', ts: Date.now() }));

// ── Register / Unregister ─────────────────────────────────────────────────────
app.use('/register', registerRouter);

// ── OAuth initiation: /connect/:platform ─────────────────────────────────────
app.use('/connect', authRouter);

// ── OAuth callback: /callback/:platform ──────────────────────────────────────
// Separate router mounted at /callback so authRouter can distinguish
const callbackRouter = require('./routes/auth'); // re-export the callback handler
app.use('/callback', callbackRouter);

// ── Posting ───────────────────────────────────────────────────────────────────
app.use('/post', postRouter);

// ── Token refresh + connection test ──────────────────────────────────────────
app.use('/refresh', refreshRouter);
app.use('/test',    refreshRouter); // GET /test/:platform is on the same router

// ── 404 ───────────────────────────────────────────────────────────────────────
app.use((_req, res) => res.status(404).json({ error: 'Not found' }));

// ── Error handler ─────────────────────────────────────────────────────────────
app.use((err, _req, res, _next) => {
  console.error(err);
  res.status(500).json({ error: err.message || 'Internal server error' });
});

app.listen(PORT, () => {
  console.log(`[relay] Listening on port ${PORT}`);
  console.log(`[relay] RELAY_SERVER_URL: ${process.env.RELAY_SERVER_URL || '(not set)'}`);
});

module.exports = app;
