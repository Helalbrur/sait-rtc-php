// The browser part of the npm package sait-rtc, with settings for the PHP server
import * as Rtc from 'sait-rtc';

const defaults = {};

// Rtc::scripts() calls this, so your own code needs no url and no auth
export function setup(options) {
  Object.assign(defaults, options);
}

// Asks the website for a token. Each time the browser connects it gets a new one.
const tokenFrom = (address) => async function getToken(done) {
  try {
    const response = await fetch(address, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
    if (response.status < 500 && response.status !== 429) return done(response.ok ? await response.json() : {});
  } catch { /* no connection, or the answer is not JSON */ }
  setTimeout(getToken, 3000, done);
};

const withDefaults = (Feature) => class extends Feature {
  constructor(options) {
    const all = { ...defaults, ...options };
    super({ ...all, auth: typeof all.auth === 'string' ? tokenFrom(all.auth) : all.auth });
  }
};

export const VoiceCall = withDefaults(Rtc.VoiceCall);
export const VideoCall = withDefaults(Rtc.VideoCall);
export const Chat = withDefaults(Rtc.Chat);
