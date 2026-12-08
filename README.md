# SIG Digital Trust development environment

Windows/WSL2 + Docker Desktop development setup for the employee identity pilot.
The architecture and business requirements are in
[the implementation plan](SIG_Digital_Trust_Implementation_Plan.md).

## First setup

Run in WSL from this directory. Required host tools: Docker with Compose, Git,
Python 3, and OpenSSL. Java and Node are supplied by the service images; native
wallet builds are a separate milestone.

```bash
python3 scripts/fetch-upstream.py
python3 scripts/bootstrap.py
scripts/compose.sh config --quiet
scripts/compose.sh up -d
scripts/compose.sh ps
python3 scripts/check-stack.py --wait 45
```

Allow the Java services time to start before running the checks.
Open **https://localhost:9443** for the upstream Verify UI. It uses a generated
local certificate. The smoke check trusts that certificate explicitly; browsers
need local certificate trust configured. No employee presentation types are
enabled yet.

| Endpoint | Purpose |
| --- | --- |
| `/v1/certify/actuator/health` | Issuer health |
| `/v1/verify/actuator/health` | Verifier health |
| `/.well-known/openid-credential-issuer` | Issuer metadata |
| `/v1/verify/did.json` | Verifier public key |

## Development issuance (Phase 1B)

```bash
python3 scripts/configure-issuer.py          # register/update the employee credential
python3 scripts/test-issuance.py             # end-to-end issuance checks (software holder)
python3 scripts/issue-offer.py SIG-TEST-001  # operator: offer URI + transaction code
```

`configure-issuer.py` is idempotent; run it after changing
`deploy/config/credentials/`. Offers are single use and short-lived and are
lost when Certify restarts. Treat an offer URI and its transaction code as bearer
secrets: deliver them through separate channels and never paste them into online
tools. Only synthetic registry records may be used until the governance approvals
in the plan are complete.

## Routine operations

```bash
scripts/compose.sh logs --tail 100 certify verify-service
scripts/compose.sh stop
scripts/compose.sh start
scripts/compose.sh down
```

`down` preserves named database and issuer-key volumes. Removing volumes loses
credentials, signing keys and database state. Keep `.env`, `.local/keys`, and the
issuer-key volume together with database backups; bootstrap never rotates them.
Do not delete `.env` while keeping an existing database: its password must match.

## Scope and boundaries

This is a **local infrastructure baseline**, not an interoperable employee wallet
deployment or production configuration. Only loopback port 9443 is published.
Upstream issuer management APIs remain available locally for development.
The local database uses its administrative account for bootstrap and services;
separate service roles and protected management routes are required before UAT.

Certify acts as its own authorization server for the pre-authorized code flow.
There is no employee sign-in yet, and no shared MOSIP demo identity provider is
used. The registry contains two clearly synthetic records (one active, one
inactive). The offer and credential-configuration APIs are unauthenticated
upstream and must stay on loopback.

The wallet source is checked out but not built. Its backend/configuration needs
will be resolved with the chosen issuance flow. Mimoto/Inji Web and an approved
OIDC provider may be needed; they are not running in this baseline. SQL Server and
the attendance application start in Phase 2.

Phone testing requires a reachable hostname, trusted HTTPS, matching issuer and
verifier identifiers, and appropriate wallet configuration. Changing only a port
or `.env` URL is insufficient: DID values and certificate names must agree too.
Localhost is currently deliberate; no LAN firewall or Windows network changes
have been made.

See [phase status and next steps](docs/implementation-status.md) and
[dependency decisions](docs/dependencies.md).
The proposed domain setup is in [the Cloudflare plan](docs/cloudflare-plan.md).
Work completed on 8 December 2026 is recorded in the
[implementation log](docs/implementation-log-2026-12-08.md).
