'use strict';

const fetch = require('node-fetch');

const LI_CLIENT_ID     = process.env.LINKEDIN_CLIENT_ID;
const LI_CLIENT_SECRET = process.env.LINKEDIN_CLIENT_SECRET;
const LI_BASE          = 'https://api.linkedin.com/v2';
const LI_AUTH_BASE     = 'https://www.linkedin.com/oauth/v2';

/**
 * Exchange an authorization code for an access + refresh token.
 */
async function exchangeCode(code, redirectUri) {
  const res = await fetch(`${LI_AUTH_BASE}/accessToken`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      grant_type:    'authorization_code',
      code,
      redirect_uri:  redirectUri,
      client_id:     LI_CLIENT_ID,
      client_secret: LI_CLIENT_SECRET,
    }),
  });
  const data = await res.json();
  if (data.error) throw new Error(data.error_description || data.error);
  return {
    access_token:  data.access_token,
    refresh_token: data.refresh_token || null,
    expires_in:    data.expires_in,
  };
}

/**
 * Refresh an expired access token using the refresh token.
 */
async function refreshAccessToken(refreshToken) {
  const res = await fetch(`${LI_AUTH_BASE}/accessToken`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      grant_type:    'refresh_token',
      refresh_token: refreshToken,
      client_id:     LI_CLIENT_ID,
      client_secret: LI_CLIENT_SECRET,
    }),
  });
  const data = await res.json();
  if (data.error) throw new Error(data.error_description || data.error);
  return {
    access_token:  data.access_token,
    refresh_token: data.refresh_token || refreshToken,
    expires_in:    data.expires_in,
  };
}

/**
 * Fetch the authenticated member's profile.
 */
async function fetchProfile(accessToken) {
  const res = await fetch(`${LI_BASE}/userinfo`, {
    headers: { Authorization: `Bearer ${accessToken}` },
  });
  const data = await res.json();
  if (data.error) throw new Error(data.error_description || data.error);
  return {
    id:      data.sub,
    name:    data.name,
    picture: data.picture || null,
  };
}

/**
 * Fetch the organizations the member administers.
 */
async function fetchOrganizations(accessToken) {
  const url = new URL(`${LI_BASE}/organizationAcls`);
  url.searchParams.set('q',              'roleAssignee');
  url.searchParams.set('role',           'ADMINISTRATOR');
  url.searchParams.set('projection',     '(elements*(organization~(id,localizedName,logoV2(original~:playableStreams))))');

  const res = await fetch(url.toString(), {
    headers: { Authorization: `Bearer ${accessToken}` },
  });
  const data = await res.json();
  if (data.error) throw new Error(data.message || 'LinkedIn org fetch failed');

  return (data.elements || []).map(el => {
    const org = el['organization~'] || {};
    const logo = org.logoV2?.['original~']?.elements?.[0]?.identifiers?.[0]?.identifier || null;
    return {
      id:      `urn:li:organization:${org.id}`,
      name:    org.localizedName || '',
      picture: logo,
    };
  });
}

/**
 * Post text/image content as a member or organization.
 */
async function post(accessToken, authorUrn, { caption, imageUrls, link }) {
  const fullText = caption + (link ? `\n\n${link}` : '');

  if (imageUrls && imageUrls.length > 0) {
    return postWithImages(accessToken, authorUrn, fullText, imageUrls);
  }

  const body = {
    author:         authorUrn,
    lifecycleState: 'PUBLISHED',
    specificContent: {
      'com.linkedin.ugc.ShareContent': {
        shareCommentary:  { text: fullText },
        shareMediaCategory: link ? 'ARTICLE' : 'NONE',
        ...(link ? {
          media: [{ status: 'READY', originalUrl: link }],
        } : {}),
      },
    },
    visibility: { 'com.linkedin.ugc.MemberNetworkVisibility': 'PUBLIC' },
  };

  const res = await fetch(`${LI_BASE}/ugcPosts`, {
    method:  'POST',
    headers: {
      Authorization:  `Bearer ${accessToken}`,
      'Content-Type': 'application/json',
      'X-Restli-Protocol-Version': '2.0.0',
    },
    body: JSON.stringify(body),
  });
  const data = await res.json();
  if (data.message && res.status >= 400) throw new Error(data.message);
  return { post_id: data.id };
}

async function postWithImages(accessToken, authorUrn, text, imageUrls) {
  // Register + upload each image
  const assets = await Promise.all(
    imageUrls.slice(0, 9).map(imgUrl => uploadImage(accessToken, authorUrn, imgUrl))
  );

  const media = assets.map(asset => ({
    status: 'READY',
    media:  asset,
  }));

  const body = {
    author:         authorUrn,
    lifecycleState: 'PUBLISHED',
    specificContent: {
      'com.linkedin.ugc.ShareContent': {
        shareCommentary:    { text },
        shareMediaCategory: 'IMAGE',
        media,
      },
    },
    visibility: { 'com.linkedin.ugc.MemberNetworkVisibility': 'PUBLIC' },
  };

  const res = await fetch(`${LI_BASE}/ugcPosts`, {
    method:  'POST',
    headers: {
      Authorization:  `Bearer ${accessToken}`,
      'Content-Type': 'application/json',
      'X-Restli-Protocol-Version': '2.0.0',
    },
    body: JSON.stringify(body),
  });
  const data = await res.json();
  if (data.message && res.status >= 400) throw new Error(data.message);
  return { post_id: data.id };
}

async function uploadImage(accessToken, authorUrn, imageUrl) {
  // Step 1: Register upload
  const regRes = await fetch(`${LI_BASE}/assets?action=registerUpload`, {
    method:  'POST',
    headers: {
      Authorization:  `Bearer ${accessToken}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      registerUploadRequest: {
        recipes:                   ['urn:li:digitalmediaRecipe:feedshare-image'],
        owner:                     authorUrn,
        serviceRelationships: [{
          relationshipType: 'OWNER',
          identifier:       'urn:li:userGeneratedContent',
        }],
      },
    }),
  });
  const regData = await regRes.json();
  if (!regData.value) throw new Error('LinkedIn image registration failed');

  const uploadUrl = regData.value.uploadMechanism['com.linkedin.digitalmedia.uploading.MediaUploadHttpRequest'].uploadUrl;
  const assetUrn  = regData.value.asset;

  // Step 2: Fetch image from URL and upload binary
  const imgRes    = await fetch(imageUrl);
  const imgBuffer = await imgRes.buffer();

  await fetch(uploadUrl, {
    method:  'PUT',
    headers: { Authorization: `Bearer ${accessToken}`, 'Content-Type': 'image/jpeg' },
    body:    imgBuffer,
  });

  return assetUrn;
}

/**
 * Verify the access token is still valid.
 */
async function testConnection(accessToken) {
  return fetchProfile(accessToken);
}

module.exports = {
  exchangeCode,
  refreshAccessToken,
  fetchProfile,
  fetchOrganizations,
  post,
  testConnection,
};
