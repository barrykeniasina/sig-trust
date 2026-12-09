# Cloudflare phone access

**Status (8 December 2026):** live through a dedicated tunnel. The two hostnames
serve only wallet- and verifier-facing paths.

| Hostname | Origin | Purpose |
| --- | --- | --- |
| `trust-issuer.support-si.quest` | `127.0.0.1:9080` (gateway, HTTP) | Issuer metadata, DID, JWKS, offers, token, credential |
| `trust-verify.support-si.quest` | `127.0.0.1:9081` (gateway, HTTP) | Verifier UI and `/v1/verify` API |

## Separation from the OpenCRVS demo

The existing OpenCRVS tunnel (`opencrvs-demo`, `~/.cloudflared/config.yml`) also routes
`certify.` and `verify.support-si.quest` and was not running at the time. It was
**not modified or started**. SIG uses its own tunnel:

- Tunnel `sig-digital-trust`, ID `4cae6451-ad27-407a-b679-d1be10069d55`.
- Ingress rules: [deploy/cloudflared/config.yml](../deploy/cloudflared/config.yml).
- Credentials: `.local/cloudflared/tunnel.json` (not tracked; keep with `.env` backups).
- `scripts/tunnel.sh start|stop|status` runs the connector in the background and
  logs to `.local/cloudflared/tunnel.log`. It is not a system service: it stops when
  WSL shuts down and must be restarted.

DNS: `support-si.quest` has a proxied wildcard record (unknown names returned
HTTP 525 at inspection). Two CNAME records were added for the SIG hostnames; they
take precedence over the wildcard, which was not changed.

> `cloudflared tunnel route dns <name> <host>` used the `tunnel:` ID from
> `~/.cloudflared/config.yml` rather than the given name, and first pointed both
> records at the OpenCRVS tunnel. They were corrected with `--overwrite-dns` and the
> SIG tunnel ID. Always pass `--config deploy/cloudflared/config.yml` and the tunnel
> ID when managing SIG routes.

## Path policy (enforced twice: tunnel ingress and nginx)

Issuer, allowlist only: `/.well-known/{openid-credential-issuer,oauth-authorization-server,did.json}`,
`/v1/certify/.well-known/{…,jwks.json}`, `GET /v1/certify/credential-offer-data/<uuid>`,
`POST /v1/certify/oauth/token`, `POST /v1/certify/issuance/credential`.

Verifier: everything under the UI and `/v1/verify/`, except swagger, API docs and
actuator; no `/v1/certify` paths.

Never public: `/pre-authorized-data`, `/credential-configurations`, `/ledger-search`,
actuator, swagger. These stay on `https://localhost:9443` only.
`python3 scripts/check-stack.py --public` checks both the allowed and refused paths.

## Identifiers

`.env` sets `SIG_ISSUER_URL`, `SIG_VERIFY_URL`, `SIG_ISSUER_DID`
(`did:web:trust-issuer.support-si.quest`) and `SIG_VERIFY_DID`
(`did:web:trust-verify.support-si.quest:v1:verify`). The previous localhost values are
saved in `.local/env.backup-before-public`. After changing them, recreate the services
and run `scripts/configure-issuer.py`. Credentials issued under the old identifiers
no longer match.

## Known behaviour and open items

- Cloudflare blocks the default Python user agent with error 1010 (browser
  integrity check). okhttp (Android), CFNetwork (iOS), browsers and curl were
  allowed. The scripts send `sig-dev-checks/1.0`.
- No Cloudflare Access policy is applied. Access login prompts would break wallet
  protocol calls; any restriction must be tested with Inji Wallet first.
- Consider Cloudflare rate limiting on `/oauth/token` and `/issuance/credential`
  before officer use.

## Demo hostname: SIG Smart Attendance (9 December 2026)

| Hostname | Origin | Purpose |
| --- | --- | --- |
| `trust-attendance.support-si.quest` | `127.0.0.1:9082` (gateway, HTTP) | Attendance portal and kiosk (`/attendance/`) |

Same tunnel (`sig-digital-trust`). The origin serves only `/attendance/…`; the issuer
portal, Certify and verifier paths return 404 there (tunnel ingress and nginx).
`check-stack.py` checks the origin; `check-stack.py --public` also requires a Cloudflare
Access login on the hostname.

Required before starting the tunnel for a demo:

1. DNS (once), with the SIG tunnel ID so the record cannot land on the OpenCRVS tunnel:
   `cloudflared tunnel --config deploy/cloudflared/config.yml route dns 4cae6451-ad27-407a-b679-d1be10069d55 trust-attendance.support-si.quest`
2. Cloudflare Access (Zero Trust dashboard → Access → Applications → Self-hosted):
   its **own** application for `trust-attendance.support-si.quest` (one app per
   hostname; a shared app broke the OpenCRVS demo login), with a policy for the demo
   audience (e.g. listed emails, one-time PIN). Do **not** put Access on
   `trust-issuer` or `trust-verify`: wallets cannot pass a login page.

Demo set-up: not on the MoF Wi-Fi (it blocks the tunnel). The presenter issues the
credential from `https://localhost:9443/issuer/` on this laptop (the QR on screen points to
the public issuer). The kiosk and portal open at
`https://trust-attendance.support-si.quest/attendance/` (kiosk: `/attendance/kiosk`).
Development passwords and the kiosk token are in `.env`; rotate them for a wider audience.

**Status (9 December 2026):** DNS record and a dedicated Access application are in place
(login at `muddy-block-cd1f.cloudflareaccess.com`, its own `kid`, separate from the OpenCRVS
apps). Before Access was enforced the route was briefly open and was closed at the tunnel;
it was reopened only after the Access 302 was confirmed. `check-stack.py --public`: 43 checks pass.
