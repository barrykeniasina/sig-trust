# Dependency baseline

## Source selection

`sources.lock.json` records immutable commits of candidate releases:

| Repository | Candidate release | Role |
| --- | --- | --- |
| inji/inji-certify | v0.14.0 | Issuer and bundled plugins |
| inji/inji-verify | v0.18.2 | Verifier backend and UI |
| inji/inji-wallet | v0.22.1 | Mobile client source |

These are candidate releases identified from upstream release listings, not a
claim that this combination has passed interoperability or security acceptance.
Keep original upstream lockfiles and licences. Fetch scripts verify exact commits
and refuse to reset an existing checkout that points elsewhere.

The checked-out root licence files identify Certify and Verify as MPL-2.0 and
Wallet as MIT. Review bundled dependency notices before distribution; this is an
inventory observation, not completion of that review.

## Container packages

- `injistack/inji-certify-with-plugins:0.14.0`: contains the issuer and supported
  plugins; no separate plugin JAR download is needed for the synthetic CSV adapter.
- `injistack/inji-verify-service:0.18.2` and `inji-verify-ui:0.18.2`: matching backend/UI.
- PostgreSQL 15 Debian image: Certify's upstream Compose uses PostgreSQL 15.
  Verify's example uses 13; this baseline shares a PostgreSQL 15 instance with
  distinct databases. Bootstrap and runtime checks must validate that deviation.
- Nginx Alpine image: local HTTPS reverse proxy.

Resolved registry digests are recorded in `deploy/compose/images.lock.yaml` after
pulling and are automatically applied by `scripts/compose.sh`. Dependency scanning
and production image acceptance remain separate gates.

Java/Maven and JavaScript dependency versions are owned by the pinned upstream
POMs and lockfiles. The Certify and Verify POMs target Java 21; their distributed
images own their runtime choice. The Wallet README specifies Node 18.17.1; assess
its build-tool support before adopting it for maintained custom wallet builds.
iOS builds require a macOS/Xcode environment, even though backend services run in WSL.

## Adaptations from upstream

- Compose project-scoped networks and persistent volumes; no shared `mosip_network`.
- Database ports and raw service ports are not published.
- Fresh local verifier Ed25519 key and issuer keystore password.
- Issuer keys persist in a named volume; the verifier key persists under `.local`.
- Issuer actuator exposure reduced to health/info; environment values hidden.
- Synthetic CSV replaces the farmer registry. Farmer credential seed removed.
- Empty verifier presentation configuration replaces shared demo issuers/wallets.
- Development issuer metadata points locally. Certify is its own authorization server
  (pre-authorized code flow, `PreAuthDataProviderPlugin`). JWKS is fetched on the
  container's own port. Pre-auth expiry uses the property names the code reads
  (`pre-auth.*`), not the upstream example's `pre-auth-code.*`. Added the
  `credentialOfferCache` that the upstream cache list omits.
- SIG Trust theme: Verify UI `car_theme` recoloured by a gateway-injected stylesheet
  (`sub_filter`); logo/favicons served by the gateway. Issuer `display` accepts flat
  values only (a nested logo map prevents Certify starting); card logo and
  background are set in the credential configuration instead.
- Gateway serves `/.well-known/oauth-authorization-server` at the root, where the
  issuer metadata's `authorization_servers` value directs wallets.

## Compatibility evidence still required

Record results for the exact release combination: OpenID4VCI draft/flow, OpenID4VP
draft and client identifier scheme, credential format, holder proof, signing
algorithm, revocation/status support, and Android/iOS support. SD-JWT remains the
preferred candidate; do not infer its complete lifecycle support from a README.

Inspect Mimoto and Inji Web dependencies if the selected wallet onboarding path
needs them. The Certify upstream example references Mimoto 0.21.0 and Inji Web
0.16.0; those are example dependencies, not approved versions for this wallet.

### Evidence recorded for Certify v0.14.0 (Phase 1B)

| Item | Observed |
| --- | --- |
| OpenID4VCI flow | Pre-authorized code with `tx_code`; offer by reference (`credential_offer_uri`) |
| Formats (DataProvider mode) | `ldp_vc`, `vc+sd-jwt` (`dc+sd-jwt` constant exists but is not configurable here) |
| Holder proof | `jwt` proof, `typ=openid4vci-proof+jwt`, key as `jwk` header or `did:jwk`/`did:key` kid; no clock skew allowed on `iat` |
| SD-JWT signing | ES256 via `CERTIFY_VC_SIGN_EC_R1`, `x5c` header; `cnf.kid` = holder DID |
| Status/revocation | Status list only for `ldp_vc` with VCDM 2.0 context; **none for SD-JWT** |
| Client authentication | Not supported for the pre-authorized flow (upstream limitation) |
| Template escaping | Velocity Tools 3.1 `EscapeTool` has no `json`; `java` is used |

Wallet (Inji Wallet v0.22.1) and verifier (Inji Verify v0.18.2) acceptance of this
credential is not yet tested.
