'use strict';

const fetch = require('node-fetch');

const FB_APP_ID     = process.env.FB_APP_ID;
const FB_APP_SECRET = process.env.FB_APP_SECRET;
const GRAPH_BASE    = 'https://graph.facebook.com/v19.0';

/**
 * Exchange a short-lived code for a long-lived user token.
 */
async function exchangeCodeForLongLivedToken(code, redirectUri) {
  const url = new URL(`${GRAPH_BASE}/oauth/access_token`);
  url.searchParams.set('client_id',     FB_APP_ID);
  url.searchParams.set('client_secret', FB_APP_SECRET);
  url.searchParams.set('redirect_uri',  redirectUri);
  url.searchParams.set('code',          code);

  const res  = await fetch(url.toString());
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);

  // Exchange for long-lived token (60 days)
  const longUrl = new URL(`${GRAPH_BASE}/oauth/access_token`);
  longUrl.searchParams.set('grant_type',        'fb_exchange_token');
  longUrl.searchParams.set('client_id',         FB_APP_ID);
  longUrl.searchParams.set('client_secret',     FB_APP_SECRET);
  longUrl.searchParams.set('fb_exchange_token', data.access_token);

  const longRes  = await fetch(longUrl.toString());
  const longData = await longRes.json();
  if (longData.error) throw new Error(longData.error.message);

  return {
    access_token: longData.access_token,
    expires_in:   longData.expires_in || 5183944,
  };
}

/**
 * Fetch the user's managed Pages and their linked Instagram accounts.
 */
async function fetchPagesAndInstagram(userToken) {
  const url = new URL(`${GRAPH_BASE}/me/accounts`);
  url.searchParams.set('access_token', userToken);
  url.searchParams.set('fields', 'id,name,access_token,picture,instagram_business_account{id,name,username,profile_picture_url}');

  const res  = await fetch(url.toString());
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);

  const pages = (data.data || []).map(p => ({
    id:           p.id,
    name:         p.name,
    access_token: p.access_token,
    picture:      p.picture?.data?.url || null,
    instagram:    p.instagram_business_account
      ? {
          id:       p.instagram_business_account.id,
          name:     p.instagram_business_account.name,
          username: p.instagram_business_account.username,
          picture:  p.instagram_business_account.profile_picture_url || null,
        }
      : null,
  }));

  return pages;
}

/**
 * Fetch the user's own profile (name + picture).
 */
async function fetchUserProfile(userToken) {
  const url = new URL(`${GRAPH_BASE}/me`);
  url.searchParams.set('access_token', userToken);
  url.searchParams.set('fields', 'id,name,picture');
  const res  = await fetch(url.toString());
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);
  return { id: data.id, name: data.name, picture: data.picture?.data?.url || null };
}

/**
 * Post a link/photo to a Facebook Page.
 */
async function postToPage(pageId, pageToken, { caption, imageUrls, link }) {
  // If there are images, post as photo(s). Otherwise post as a link.
  if (imageUrls && imageUrls.length > 0) {
    if (imageUrls.length === 1) {
      return postSinglePhoto(pageId, pageToken, imageUrls[0], caption, link);
    }
    return postMultiPhoto(pageId, pageToken, imageUrls, caption, link);
  }

  const url  = `${GRAPH_BASE}/${pageId}/feed`;
  const body = new URLSearchParams({ access_token: pageToken, message: caption });
  if (link) body.set('link', link);

  const res  = await fetch(url, { method: 'POST', body });
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);
  return { post_id: data.id };
}

async function postSinglePhoto(pageId, pageToken, imageUrl, caption, link) {
  const url  = `${GRAPH_BASE}/${pageId}/photos`;
  const body = new URLSearchParams({
    access_token: pageToken,
    url:          imageUrl,
    caption:      caption + (link ? `\n\n${link}` : ''),
  });
  const res  = await fetch(url, { method: 'POST', body });
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);
  return { post_id: data.post_id || data.id };
}

async function postMultiPhoto(pageId, pageToken, imageUrls, caption, link) {
  // Upload each photo as unpublished, then create a multi-photo post
  const uploadedIds = await Promise.all(
    imageUrls.slice(0, 10).map(async imgUrl => {
      const body = new URLSearchParams({
        access_token: pageToken,
        url:          imgUrl,
        published:    'false',
      });
      const res  = await fetch(`${GRAPH_BASE}/${pageId}/photos`, { method: 'POST', body });
      const data = await res.json();
      if (data.error) throw new Error(data.error.message);
      return data.id;
    })
  );

  const feedBody = new URLSearchParams({
    access_token: pageToken,
    message:      caption + (link ? `\n\n${link}` : ''),
  });
  uploadedIds.forEach(id => feedBody.append('attached_media[]', JSON.stringify({ media_fbid: id })));

  const res  = await fetch(`${GRAPH_BASE}/${pageId}/feed`, { method: 'POST', body: feedBody });
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);
  return { post_id: data.id };
}

/**
 * Post a photo to an Instagram Business account via the Graph API.
 */
async function postToInstagram(igAccountId, pageToken, { caption, imageUrls, link }) {
  const imageUrl = imageUrls && imageUrls.length > 0 ? imageUrls[0] : null;
  if (!imageUrl) throw new Error('Instagram requires at least one image.');

  const fullCaption = caption + (link ? `\n\n${link}` : '');

  if (imageUrls.length > 1) {
    return postInstagramCarousel(igAccountId, pageToken, imageUrls, fullCaption);
  }

  // Single image
  const createRes = await fetch(`${GRAPH_BASE}/${igAccountId}/media`, {
    method: 'POST',
    body: new URLSearchParams({
      access_token: pageToken,
      image_url:    imageUrl,
      caption:      fullCaption,
    }),
  });
  const createData = await createRes.json();
  if (createData.error) throw new Error(createData.error.message);

  const publishRes = await fetch(`${GRAPH_BASE}/${igAccountId}/media_publish`, {
    method: 'POST',
    body: new URLSearchParams({
      access_token:    pageToken,
      creation_id:     createData.id,
    }),
  });
  const publishData = await publishRes.json();
  if (publishData.error) throw new Error(publishData.error.message);
  return { post_id: publishData.id };
}

async function postInstagramCarousel(igAccountId, pageToken, imageUrls, caption) {
  const childIds = await Promise.all(
    imageUrls.slice(0, 10).map(async imageUrl => {
      const res = await fetch(`${GRAPH_BASE}/${igAccountId}/media`, {
        method: 'POST',
        body: new URLSearchParams({
          access_token: pageToken,
          image_url:    imageUrl,
          is_carousel_item: 'true',
        }),
      });
      const data = await res.json();
      if (data.error) throw new Error(data.error.message);
      return data.id;
    })
  );

  const carouselRes = await fetch(`${GRAPH_BASE}/${igAccountId}/media`, {
    method: 'POST',
    body: new URLSearchParams({
      access_token: pageToken,
      media_type:   'CAROUSEL',
      children:     childIds.join(','),
      caption,
    }),
  });
  const carouselData = await carouselRes.json();
  if (carouselData.error) throw new Error(carouselData.error.message);

  const publishRes = await fetch(`${GRAPH_BASE}/${igAccountId}/media_publish`, {
    method: 'POST',
    body: new URLSearchParams({
      access_token: pageToken,
      creation_id:  carouselData.id,
    }),
  });
  const publishData = await publishRes.json();
  if (publishData.error) throw new Error(publishData.error.message);
  return { post_id: publishData.id };
}

/**
 * Verify a page token is still valid.
 */
async function testPageConnection(pageId, pageToken) {
  const url = new URL(`${GRAPH_BASE}/${pageId}`);
  url.searchParams.set('access_token', pageToken);
  url.searchParams.set('fields', 'id,name,picture');
  const res  = await fetch(url.toString());
  const data = await res.json();
  if (data.error) throw new Error(data.error.message);
  return { id: data.id, name: data.name, picture: data.picture?.data?.url || null };
}

module.exports = {
  exchangeCodeForLongLivedToken,
  fetchPagesAndInstagram,
  fetchUserProfile,
  postToPage,
  postToInstagram,
  testPageConnection,
};
