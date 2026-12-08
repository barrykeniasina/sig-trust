# Cloudflare phone-access plan

The existing local Cloudflare configuration already routes:

- `si-civilreg.support-si.quest` to the civil-registration application.
- `certify.support-si.quest` to the civil-registration demo issuer.
- `verify.support-si.quest` to the civil-registration demo verifier.

Use independent names for SIG employee credentials:

| Proposed name | Service |
| --- | --- |
| `trust-issuer.support-si.quest` | SIG issuer wallet-facing endpoints |
| `trust-verify.support-si.quest` | SIG verifier UI and presentation endpoints |

No existing tunnel configuration or DNS records have been changed. At inspection,
no WSL `cloudflared` process was found; the connector may run elsewhere or be stopped.

Before enabling the routes:

1. Configure these URLs as the issuer/authorization metadata and verifier base URL.
2. Configure the corresponding `did:web` identifiers and wallet trust configuration.
3. Add separate gateway virtual hosts/origin ports that expose only the required
   wallet-facing paths; retain local management and health access on localhost.
4. Use Cloudflare's public HTTPS certificates for phones. The connector can reach
   dedicated HTTP listeners bound to loopback, or verify the local TLS certificate.
5. Prepare additions to the existing ingress configuration before its final 404
   rule, validate them with cloudflared, and create DNS routes for the two new names.
6. Reload/restart the correct connector using its established service manager,
   preserving all civil-registration routes. Identify that manager first.
7. Verify public metadata, DID resolution, actual mobile requests, and rejection
   of public management paths. Run credential lifecycle checks before officer use.

Wallet-facing issuer paths for the pre-authorized flow (allowlist candidates):
`/.well-known/openid-credential-issuer`, `/.well-known/oauth-authorization-server`,
`/.well-known/did.json`, `/v1/certify/.well-known/jwks.json`,
`/v1/certify/credential-offer-data/*`, `/v1/certify/oauth/token` and
`/v1/certify/issuance/credential`. `/v1/certify/pre-authorized-data`,
`/v1/certify/credential-configurations` and `/v1/certify/ledger-search` are
unauthenticated issuance-management APIs and must never be public.

Do not point a public route at the entire current localhost gateway: it intentionally
includes development management APIs. Interactive Cloudflare Access prompts on
protocol endpoints also require wallet compatibility testing.

Tunnel activation belongs to Phase 1A phone readiness, after these local service
checks. Local infrastructure readiness alone does not mean phones can use it yet.
