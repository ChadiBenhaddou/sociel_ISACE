# Social Auto Publisher — Full Setup Guide

A two-component system: a central **Relay Server** (Node.js) you deploy once, and a **WordPress plugin** that connects to it. Your Facebook/LinkedIn app credentials live only on the relay server — WordPress sites never see them.

---

## Architecture Overview

```
WordPress Site → Relay Server → Facebook / Instagram / LinkedIn
                     ↑
              (holds App credentials,
               encrypts tokens,
               calls platform APIs)
```

---

## Part 1 — Deploy the Relay Server

### Option A: Railway (recommended, free tier available)

1. **Create a Railway account** at [railway.app](https://railway.app)
2. **New Project → Deploy from GitHub Repo** (or use the CLI: `railway up`)
3. Select the `relay-server/` folder as your project root
4. Railway auto-detects the `Dockerfile` and builds it
5. **Add a Volume** → mount it at `/app/data` (persists the SQLite database across deploys)
6. **Set environment variables** (Settings → Variables):

| Variable | Value |
|---|---|
| `FB_APP_ID` | Your Facebook App ID |
| `FB_APP_SECRET` | Your Facebook App Secret |
| `LINKEDIN_CLIENT_ID` | Your LinkedIn Client ID |
| `LINKEDIN_CLIENT_SECRET` | Your LinkedIn Client Secret |
| `RELAY_SERVER_URL` | The Railway-assigned URL, e.g. `https://sap-relay.up.railway.app` |
| `MASTER_KEY` | 64-char hex string — run `node -e "console.log(require('crypto').randomBytes(32).toString('hex'))"` |

7. Deploy. Visit `https://your-relay.railway.app/health` — you should see `{"status":"ok"}`.

### Option B: Render (free tier, spins down after inactivity)

1. Create account at [render.com](https://render.com)
2. **New → Web Service → Connect your repo**
3. Render detects `render.yaml` automatically
4. Fill in the same environment variables as above
5. Add a **Disk** named `relay-data` mounted at `/app/data`

### Option C: Any VPS (DigitalOcean, Hetzner, etc.)

```bash
git clone your-repo
cd relay-server
cp .env.example .env
# Edit .env with your credentials
npm install --omit=dev
node server.js
# Or use PM2: pm2 start server.js --name sap-relay
```

---

## Part 2 — Register a Facebook Developer App

1. Go to [developers.facebook.com](https://developers.facebook.com) → **My Apps → Create App**
2. Choose **Business** type
3. In the App Dashboard, go to **Add Products → Facebook Login → Set Up**
4. Under **Facebook Login → Settings**, add these **Valid OAuth Redirect URIs**:
   ```
   https://your-relay.railway.app/callback/facebook
   ```
5. Go to **App Settings → Basic** and copy your **App ID** and **App Secret**
6. Required permissions (add under **App Review → Permissions and Features**):
   - `pages_show_list`
   - `pages_read_engagement`
   - `pages_manage_posts`
   - `instagram_basic`
   - `instagram_content_publish`
7. For production, submit the app for review with those permissions
8. Paste App ID and App Secret into your relay server environment variables

---

## Part 3 — Register a LinkedIn Developer App

1. Go to [linkedin.com/developers](https://www.linkedin.com/developers/) → **Create App**
2. Fill in your app name, LinkedIn Page (required), and logo
3. Under **Auth → OAuth 2.0 settings**, add:
   ```
   https://your-relay.railway.app/callback/linkedin
   ```
4. Under **Products**, request access to:
   - **Share on LinkedIn** (gives `w_member_social`)
   - **Marketing Developer Platform** (gives `w_organization_social`, `rw_organization_admin`)
5. Copy **Client ID** and **Client Secret** into your relay server environment variables
6. Note: LinkedIn access tokens expire in 60 days; refresh tokens last 1 year

---

## Part 4 — Install the WordPress Plugin

1. Copy the `social-auto-publisher/` folder into `wp-content/plugins/`
2. In WordPress Admin → **Plugins**, activate **Social Auto Publisher**
3. Go to **Settings → Social Auto Publisher**
4. On the **Setup** tab:
   - Enter your relay server URL (e.g. `https://sap-relay.railway.app`)
   - Click **Save & Register** — the plugin registers your site with the relay and receives a unique `site_token`
   - Click **Test Connection** to confirm the relay is reachable
5. That's it — no App IDs, no secrets to configure in WordPress

---

## Part 5 — Connect Facebook / Instagram

1. Go to **Settings → Social Auto Publisher → Facebook**
2. Click **Connect Facebook Account**
3. A popup opens taking you through Facebook Login on the relay server
4. Approve the requested permissions (manage pages, post to Instagram, etc.)
5. The popup closes and the settings page refreshes showing:
   - Green badge: **Connected as: Your Name**
   - Dropdown: **Post to Page** — choose which Facebook Page to publish to
6. Switch to the **Instagram** tab — if your chosen Page has a linked Instagram Business account, it appears automatically

---

## Part 6 — Connect LinkedIn

1. Go to **Settings → Social Auto Publisher → LinkedIn**
2. Click **Connect LinkedIn Account**
3. Popup → LinkedIn Login → Approve permissions
4. After connecting:
   - Personal profile and any Company Pages you admin appear in the dropdown
   - Token expiry indicator shows when to reconnect (every ~60 days)
   - Use **Refresh Token** to extend without reconnecting (if refresh tokens are enabled on your LinkedIn app)

---

## Part 7 — Configure Publishing Behavior

Go to **Settings → Social Auto Publisher → General**:

| Setting | Description |
|---|---|
| Enable Platforms | Toggle Facebook / Instagram / LinkedIn independently |
| Post Delay | Minutes to wait after publishing before pushing to social (uses WP-Cron) |
| Caption Sentences | How many sentences from post content to use as the caption |
| Images to Include | Featured only / All images / First N images |
| Hashtags | Appended to every post (space or comma-separated) |
| Per-Post Meta Box | Show override controls on each post edit screen |

---

## End-to-End Flow (what happens when you publish a post)

```
1. WordPress publishes post
2. publish_post hook fires → SAP_Publisher::on_publish()
3. Caption built from post content + hashtags
4. Image URLs collected based on image mode setting
5. For each enabled platform:
   a. POST https://relay-server/post/{platform}
      Header: X-Site-Token: {your_site_token}
      Body:   { caption, image_urls, link, selected_account_id }
   b. Relay decrypts stored token for your site
   c. Relay calls Facebook / LinkedIn API
   d. Returns { success, post_id } or { error }
6. Result logged to wp_sap_logs table
7. View results in Settings → Social Auto Publisher → Logs
```

---

## Security Model

- Your Facebook/LinkedIn App ID and Secret **never leave the relay server**
- Tokens are encrypted with **AES-256-GCM** using a site-specific key derived from your site URL + MASTER_KEY
- Even if the SQLite database is stolen, tokens cannot be decrypted without the MASTER_KEY
- Each WordPress site gets a unique `site_token` (UUID) that authorizes it to use the relay
- All relay endpoints that perform actions require `X-Site-Token` header

---

## Troubleshooting

**"Site not registered"** — The relay doesn't know about your WordPress site yet. Go to Setup tab, re-enter the relay URL, and click Save & Register.

**"Decrypt failed"** — The MASTER_KEY changed after tokens were stored. Reconnect all platforms.

**Facebook posts not appearing** — Check that the selected Page has `pages_manage_posts` permission. Check Logs tab for the error message.

**Instagram requires at least one image** — Instagram's API requires an image. Make sure the post has a featured image or images in content, and `enable_instagram` image settings are configured.

**LinkedIn "token expired"** — Click Reconnect on the LinkedIn tab. If your LinkedIn app has offline refresh tokens enabled, use the Refresh Token button instead.

**WP-Cron not firing** — If using post delay, make sure WP-Cron is running. On busy sites, replace with a real cron job: `*/5 * * * * curl https://yoursite.com/wp-cron.php`
