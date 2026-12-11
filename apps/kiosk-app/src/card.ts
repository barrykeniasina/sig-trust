// Offline check of a printed QR card (see docs/qr-card-face-check-and-offline-kiosk.md).
// The QR holds a compact JWS signed with Ed25519: header {alg: EdDSA, typ: sigcard, kid},
// payload {v: 1, cid, sub, iat, exp}. The tablet checks the signature with the public keys
// from /cards/trust, the dates, and the list of refused cards. The server checks again
// when the clock-in arrives (it also knows about cards cancelled since the last update).
import * as ed from '@noble/ed25519';
import { sha512 } from '@noble/hashes/sha2.js';

ed.hashes.sha512 = sha512;

export interface CardKey {
  kid: string;
  kty: string;
  crv: string;
  x: string;
}

export interface TrustList {
  keys: CardKey[];
  refused_cards: string[];
  /** Face templates of active card holders by employee number (base64, 128 x float32). */
  faces?: Record<string, string>;
  face_threshold?: number;
  generated_at: string;
}

export interface CardClaims {
  v: 1;
  cid: string;
  sub: string;
  iat: number;
  exp: number;
}

export type CardCheck = { ok: true; claims: CardClaims } | { ok: false; reason: CardRefusal };

export type CardRefusal =
  | 'CARD_MALFORMED'
  | 'CARD_UNKNOWN_KEY'
  | 'CARD_SIGNATURE_INVALID'
  | 'CARD_NOT_YET_VALID'
  | 'CARD_EXPIRED'
  | 'CARD_REFUSED'
  | 'NO_TRUST_LIST';

/** Same tolerance as the server for a card printed "in the future" by a few minutes. */
const CLOCK_SKEW_SECONDS = 300;

const B64URL = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

export function b64urlDecode(text: string): Uint8Array {
  const clean = text.replace(/=+$/, '');
  if (!/^[A-Za-z0-9_-]*$/.test(clean) || clean.length % 4 === 1) throw new Error('not base64url');
  const out = new Uint8Array(Math.floor((clean.length * 3) / 4));
  let buffer = 0;
  let bits = 0;
  let index = 0;
  for (const char of clean) {
    buffer = (buffer << 6) | B64URL.indexOf(char);
    bits += 6;
    if (bits >= 8) {
      bits -= 8;
      out[index++] = (buffer >> bits) & 0xff;
    }
  }
  return out;
}

// Card tokens are ASCII only (employee numbers are [A-Za-z0-9._-]), and Hermes may lack
// TextDecoder: convert bytes directly. A non-ASCII byte makes the card unreadable.
function ascii(bytes: Uint8Array): string {
  let text = '';
  for (const b of bytes) {
    if (b > 0x7e) throw new Error('not ASCII');
    text += String.fromCharCode(b);
  }
  return text;
}

function asciiBytes(text: string): Uint8Array {
  return Uint8Array.from(text, (c) => c.charCodeAt(0));
}

/** Check a scanned card at time `atMs` (default now). */
export function checkCard(token: string, trust: TrustList | null, atMs = Date.now()): CardCheck {
  if (!trust) return { ok: false, reason: 'NO_TRUST_LIST' };
  const parts = token.trim().split('.');
  if (parts.length !== 3 || token.length > 1024) return { ok: false, reason: 'CARD_MALFORMED' };
  let header: any;
  let claims: any;
  let signature: Uint8Array;
  try {
    header = JSON.parse(ascii(b64urlDecode(parts[0])));
    claims = JSON.parse(ascii(b64urlDecode(parts[1])));
    signature = b64urlDecode(parts[2]);
  } catch {
    return { ok: false, reason: 'CARD_MALFORMED' };
  }
  if (header?.alg !== 'EdDSA' || header?.typ !== 'sigcard' || typeof header?.kid !== 'string' || signature.length !== 64) {
    return { ok: false, reason: 'CARD_MALFORMED' };
  }
  const key = trust.keys.find((k) => k.kid === header.kid && k.kty === 'OKP' && k.crv === 'Ed25519');
  if (!key) return { ok: false, reason: 'CARD_UNKNOWN_KEY' };
  let valid = false;
  try {
    valid = ed.verify(signature, asciiBytes(`${parts[0]}.${parts[1]}`), b64urlDecode(key.x));
  } catch {
    valid = false;
  }
  if (!valid) return { ok: false, reason: 'CARD_SIGNATURE_INVALID' };
  if (claims?.v !== 1 || typeof claims.cid !== 'string' || typeof claims.sub !== 'string'
    || !Number.isInteger(claims.iat) || !Number.isInteger(claims.exp)) {
    return { ok: false, reason: 'CARD_MALFORMED' };
  }
  const now = Math.floor(atMs / 1000);
  if (claims.iat > now + CLOCK_SKEW_SECONDS) return { ok: false, reason: 'CARD_NOT_YET_VALID' };
  if (claims.exp <= now) return { ok: false, reason: 'CARD_EXPIRED' };
  if (trust.refused_cards.includes(claims.cid)) return { ok: false, reason: 'CARD_REFUSED' };
  return { ok: true, claims: claims as CardClaims };
}

/** What to tell the person at the kiosk. */
export const REFUSAL_TEXT: Record<string, string> = {
  CARD_MALFORMED: 'This is not a SIG employee card.',
  CARD_UNKNOWN_KEY: 'This card was not issued by SIG, or the kiosk needs an update.',
  CARD_SIGNATURE_INVALID: 'This card is not genuine.',
  CARD_NOT_YET_VALID: 'This card is not valid yet. Check the kiosk clock.',
  CARD_EXPIRED: 'This card has expired. Ask HR for a new one.',
  CARD_REFUSED: 'This card has been cancelled. Ask HR.',
  CARD_CANCELLED: 'This card has been cancelled. Ask HR.',
  CARD_REPLACED: 'This card has been replaced by a newer one.',
  CARD_UNKNOWN: 'This card is not known. Ask HR.',
  EMPLOYEE_INACTIVE: 'This card belongs to an employee who is no longer active.',
  NO_TRUST_LIST: 'The kiosk has not loaded the card keys yet. Connect it to the network once.',
  PHOTO_INVALID: 'The photo could not be used.',
  OCCURRED_AT_INVALID: 'The kiosk clock is wrong. Ask an administrator.',
};
