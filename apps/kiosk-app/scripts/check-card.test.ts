// Tests the tablet's offline card check (src/card.ts) against real data from the server.
// Run by scripts/test-card-kiosk.py, which passes on stdin:
//   {"trust": <GET /cards/trust>, "token": "<active card>", "cancelled": "<card id on the refused list>"}
// Prints PASS/FAIL lines; exits non-zero on any failure.
import { checkCard, type TrustList } from '../src/card.ts';

const input = JSON.parse(await new Promise<string>((resolve) => {
  let data = '';
  process.stdin.on('data', (chunk) => (data += chunk));
  process.stdin.on('end', () => resolve(data));
}));
const trust: TrustList = input.trust;
const token: string = input.token;
let failed = 0;
const check = (name: string, ok: boolean, detail?: unknown) => {
  console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ` — ${JSON.stringify(detail)}`}`);
  if (!ok) failed++;
};
const reason = (r: ReturnType<typeof checkCard>) => (r.ok ? 'OK' : r.reason);

const good = checkCard(token, trust);
check('tablet accepts a genuine card offline', good.ok, good);
const [h, p, s] = token.split('.');
const claims = JSON.parse(Buffer.from(p, 'base64url').toString());
const forged = Buffer.from(JSON.stringify({ ...claims, sub: 'SIG-TEST-001' })).toString('base64url');
check('tablet refuses a card with a changed employee number', reason(checkCard(`${h}.${forged}.${s}`, trust)) === 'CARD_SIGNATURE_INVALID');
const flipped = s.slice(0, 10) + (s[10] === 'A' ? 'B' : 'A') + s.slice(11);
check('tablet refuses a card with a damaged signature', reason(checkCard(`${h}.${p}.${flipped}`, trust)) === 'CARD_SIGNATURE_INVALID');
check('tablet refuses text that is not a card', reason(checkCard('https://example.com/', trust)) === 'CARD_MALFORMED');
check('tablet refuses a card after its expiry date', reason(checkCard(token, trust, (claims.exp + 1) * 1000)) === 'CARD_EXPIRED');
check('tablet refuses a card before it was printed', reason(checkCard(token, trust, (claims.iat - 3600) * 1000)) === 'CARD_NOT_YET_VALID');
check('tablet refuses a card on the refused list',
  reason(checkCard(token, { ...trust, refused_cards: [...trust.refused_cards, claims.cid] })) === 'CARD_REFUSED');
check('tablet refuses a card signed with a key it does not know', reason(checkCard(token, { ...trust, keys: [] })) === 'CARD_UNKNOWN_KEY');
check('tablet without card keys says so', reason(checkCard(token, null)) === 'NO_TRUST_LIST');
check('the cancelled card is on the list the tablet downloaded', trust.refused_cards.includes(input.cancelled));
process.exit(failed ? 1 : 0);
