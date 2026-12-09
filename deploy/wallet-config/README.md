# SIG Trust Wallet settings ("Mimoto" subset)

Inji Wallet reads its settings from a Mimoto server (`MIMOTO_HOST`). SIG Trust Wallet uses
`https://trust-issuer.support-si.quest`, where the gateway serves these files read-only:

| Wallet call | File |
| --- | --- |
| `GET /v1/mimoto/allProperties` | `allProperties.json` (app settings; same keys as MOSIP Mimoto) |
| `GET /v1/mimoto/issuers` | `issuers.json` (empty: credentials come only from offer QR codes) |
| `GET /v1/mimoto/verifiers` | `verifiers.json` (empty: the SIG verifier is identified by its DID) |

The wallet caches them for `cacheTTLInMilliSeconds` (1 hour). Other Mimoto and eSignet
calls are not used by the SIG flows and return 404.
