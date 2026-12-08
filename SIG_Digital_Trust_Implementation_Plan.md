# SIG Digital Trust
## Digital Employee Identity, Wallet and Smart Attendance — Implementation Plan

**Version:** 1.0 | **Date:** 8 December 2026 | **Status:** Proposed for review  
**Proposed owner:** SIG ICT Services (ICTS)  
**Delivery teams:** Information Systems; Digital Transformation & Strategic Projects  
**First relying party:** SIG Smart Attendance

## 1. Executive summary

Establish a reusable government credential platform using MOSIP Inji components and OpenID credential protocols. The first pilot will issue digital employee IDs to ICTS officers and enable verified clock-in and clock-out at registered office terminals. Start with dynamic QR presentation; investigate NFC and BLE after the core system is secure and operational. Keep identity issuance, verification and attendance separate so future government services can reuse the trust infrastructure.

This is an employee credential pilot, not a national identity register. ICTS must obtain HR and management authorisation to issue employment credentials. No MOSIP Core or OpenCRVS deployment is required for the pilot. National identity and civil registration integration may be considered later under the appropriate authorities.

## 2. Objectives and scope

- Issue cryptographically signed, holder-bound employee credentials to authorised officers.
- Verify credentials and record attendance using trusted server timestamps.
- Support Android and iOS, accessible alternatives, credential renewal and revocation.
- Prevent replay, duplicate attendance events and unauthorised issuance; reduce remote clock-in risk.
- Provide management reporting, corrections, leave and official-duty workflows.
- Establish reusable APIs, trust policies and operational documentation.

**Out of scope initially:** national identity enrolment, central biometric collection, automatic payroll deductions, physical door unlocking, production offline attendance, and guaranteed NFC interoperability.

## 3. Architecture and technology decisions

```mermaid
flowchart TD
 HR[Authoritative HR employee registry] --> REG[Employee registry adapter]
 REG --> ISS[Inji Certify / SIG Issuer]
 IDP[Entra ID or approved identity provider] --> ISS
 ISS -->|OpenID4VCI| WAL[Inji Wallet / SIG Wallet]
 WAL -->|OpenID4VP presentation| VER[Inji Verify / verification backend]
 KIOSK[Registered office kiosk] --> VER
 TRUST[Issuer trust, keys and credential status] --> ISS
 TRUST --> VER
 VER -->|Authenticated verification result| ATT[Laravel attendance API]
 ATT --> DB[(SQL Server attendance database)]
 ATT --> DASH[React or Next.js management dashboard]
 ATT --> EXP[Approved HR / Aurion export]
```

| Layer | Proposed implementation |
|---|---|
| Issuer | Inji Certify, configured for employee data and approved identity provider |
| Wallet | Inji Wallet, initially upstream build; branding only after interoperability testing |
| Verifier | Inji Verify backend and compatible integration SDK, subject to version validation |
| Protocols | OpenID4VCI and OpenID4VP, mutually supported versions pinned |
| Credential | Holder-bound SD-JWT VC preferred; confirm issuer, wallet, verifier and status support |
| Business API | Laravel, supported release, REST and background jobs |
| Dashboard/kiosk | React or Next.js, managed Android tablet kiosk browser |
| Storage | SQL Server for attendance; Inji dependencies use their supported native stores |
| Hosting | SIG ICTS data centre, Docker-based deployment where supported, Nginx reverse proxy |
| Identity provider | Entra ID or approved OIDC provider, with MFA for administrators |

Avoid modifying MOSIP Core. Prefer configuration and extension points over forks; maintain a fork only where necessary, with upstream merge and security patch procedures. Do not assume the Inji SDK alone performs all server-side validation. Verify exact upstream release capabilities before selecting components.

## 4. Governance and roles

| Role | Responsibility |
|---|---|
| Executive sponsor | Approves pilot, budget, policy and expansion |
| Deputy Director | Accountable for delivery, architecture and cross-team coordination |
| Information Systems | APIs, SQL Server, HR adapter, reporting, operations |
| Digital Transformation & Strategic Projects | Credential architecture, interoperability, pilot adoption, trust framework |
| HR | Authoritative employment data, eligibility, leave, correction approval |
| Security/infrastructure | PKI, secrets, network, monitoring, incident response |
| Supervisor | Reviews attendance exceptions for assigned officers |
| Officer | Accepts credential, authenticates wallet, reports loss and disputes |
| Auditor | Read-only access to authorised audit records |

Separate issuer operator, approver, security administrator and attendance administrator permissions. Require documented delegation from HR. Establish privacy notice, retention schedule, employee consultation, appeal process and a non-smartphone alternative before live use.

## 5. Credential lifecycle

1. HR confirms active employment and a stable employee identifier.
2. Registry adapter imports minimal approved attributes; reconcile duplicate or missing IDs.
3. Officer signs in using approved identity proofing and MFA where applicable.
4. Issuer authorises issuance and creates a short-lived, single-use offer; never expose employee data in a public QR.
5. Wallet generates or uses a protected holder key and proves possession during issuance.
6. Issuer signs credential and registers status where supported.
7. Officer accepts credential; verify a test presentation before activating attendance access.
8. Renew before expiry, update changed attributes by reissue, revoke on separation or compromise.
9. Lost phone: verify identity through HR/helpdesk, revoke old credential and issue to new wallet. Do not transfer private keys through ordinary backups.

### 5.1 Illustrative logical credential claims

```json
{
  "credential_type": "SIGEmployeeCredential",
  "employee_id": "SIG-ICTS-001",
  "full_name": "Example Officer",
  "organisation": "Solomon Islands Government",
  "division": "ICT Services",
  "department": "Information Systems",
  "issuer": "https://issuer.example.gov.sb",
  "issued_at": "2027-01-01T00:00:00Z",
  "expires_at": "2028-01-01T00:00:00Z"
}
```

This is a logical example, not a wire-format SD-JWT VC. Implement actual type identifiers, signature, holder-key confirmation, status and disclosure claims according to the pinned specification and libraries. Domain names and validity periods are placeholders. Attendance should request only employee identifier and necessary eligibility evidence; avoid salary, address, bank details and unnecessary photographs. Current employment must be checked independently of a stale claim.

## 6. Clock-in and clock-out workflow

```mermaid
sequenceDiagram
 participant K as Kiosk
 participant V as Verifier
 participant W as Officer wallet
 participant A as Attendance API
 participant D as SQL Server
 K->>V: Create session (terminal, action)
 V-->>K: Short-lived presentation request QR
 W->>V: Present credential and holder proof
 V->>V: Validate trust, nonce, audience, status and eligibility
 V->>A: Authenticated result with unique event ID
 A->>D: Atomic event insert and session consumption
 D-->>A: Committed event and server time
 A-->>K: Success or actionable error
```

- Officer explicitly selects IN or OUT; avoid blindly toggling based on last event.
- Kiosk authenticates using a provisioned device identity. Session is bound to terminal, site, action and expiry (proposed 60 seconds, configurable).
- Wallet requests consent and local authentication when supported. No biometric template is sent to ICTS.
- Verifier checks signature, issuer allowlist, credential type, validity, status, holder proof, nonce, audience, request binding and active employment.
- Attendance backend consumes a successful verification exactly once and records UTC server time, displaying Pacific/Guadalcanal local time.
- Kiosk shows minimal confirmation, then clears personal data. Failure must not create attendance.
- Dynamic QR can be relayed remotely. Supervised kiosk placement, short-lived sessions and later proximity controls reduce but do not eliminate this risk.

### 6.1 NFC and BLE design

NFC is a phase-four research item, not an assumed Inji feature. Prototype a terminal NFC tag or reader initiating a fresh wallet presentation session; do not treat a static tag, phone UID or static credential QR as authentication. Test Android and iOS separately, including app launch, wallet consent, locked devices and reader compatibility. BLE may provide a local transport or proximity signal but is not reliable proof of distance by itself. Evaluate relay resistance and retain QR fallback. Do not deploy production NFC until security and usability acceptance tests pass.

## 7. Attendance business requirements

| ID | Requirement |
|---|---|
| ATT-01 | Record verified IN/OUT events with server timestamp, employee and site |
| ATT-02 | Reject replay; handle duplicate submissions idempotently |
| ATT-03 | Configurable schedules, holidays, shifts, grace periods and overnight work |
| ATT-04 | Identify missing punches, lateness, early departure and exceptions |
| ATT-05 | Support leave, official duty, remote work and approved manual entries |
| ATT-06 | Officer can view own attendance and request correction |
| ATT-07 | Supervisor approves/rejects corrections; HR handles escalation |
| ATT-08 | Preserve original events; adjustments are separate auditable records |
| ATT-09 | Daily, weekly and monthly reports with department/site filters |
| ATT-10 | Export approved timesheets; no automatic payroll impact during pilot |
| ATT-11 | Alternative attendance for no phone, inaccessible device or outage |
| ATT-12 | Role-based access, audit trail, configurable retention and export controls |

Attendance indicates recorded presence events, not continuous presence or productivity. Missing punches must not automatically imply absence or misconduct. Calculate working time using approved shift rules and paired events, flag anomalies for review, and apply leave/holiday rules before reporting.

## 8. SQL Server data model

| Table | Key fields and purpose |
|---|---|
| Employees | EmployeeId PK, HRReference unique, DisplayName, DepartmentId, EmploymentStatus, UpdatedAtUtc |
| Departments | DepartmentId PK, Name, ParentId |
| Sites | SiteId PK, Name, TimeZone, Active |
| Terminals | TerminalId PK, SiteId FK, DeviceKeyReference, Status, LastSeenUtc |
| CredentialReferences | CredentialRef PK, EmployeeId FK, IssuerId, Status, ExpiryUtc; no raw credential |
| VerificationSessions | SessionId PK, TerminalId FK, Action, NonceHash, ExpiresAtUtc, ConsumedAtUtc, State |
| VerificationResults | VerificationId PK, SessionId unique FK, EmployeeId FK, VerifiedAtUtc, PolicyVersion, Outcome |
| AttendanceEvents | EventId PK, VerificationId unique FK (nullable for approved manual entries), EmployeeId FK, SiteId FK, TerminalId FK, EventType, OccurredAtUtc, Source |
| Shifts / Assignments | ShiftId, start/end local time, grace rules, effective dates, employee assignments |
| LeaveAndDuty | EmployeeId, date range, category, approval reference |
| CorrectionRequests | RequestId, EmployeeId, original event reference, proposed change, reason, status, approver |
| Timesheets | EmployeeId, period, calculated minutes, approval status, version |
| AuditEvents | ActorId, action, object reference, timestamp, correlation ID, redacted metadata |

Use datetime2 UTC, foreign keys, check constraints, unique verification IDs and indexes on employee/time and site/time. Consume session and insert event within a transaction; enforce uniqueness at database level. Separate manual entry approval from credential-based verification. Encrypt backups and restrict database accounts. Never store raw presentations, private keys or biometric data in attendance tables.

## 9. API contracts (proposed custom endpoints)

| Method/path | Purpose | Caller |
|---|---|---|
| POST /api/v1/verification-sessions | Create terminal-bound challenge | Registered kiosk |
| GET /api/v1/verification-sessions/{id} | Poll minimal session outcome | Owning kiosk |
| POST /internal/v1/verification-results | Submit authenticated verification outcome | Verifier service |
| GET /api/v1/me/attendance | Officer's own records | Officer |
| POST /api/v1/corrections | Request correction | Officer |
| POST /api/v1/corrections/{id}/decision | Approve/reject | Authorised supervisor |
| GET /api/v1/reports/attendance | Filtered reporting | HR/management |
| POST /api/v1/timesheets/{id}/approve | Approve period | HR |
| POST /api/v1/terminals/{id}/disable | Disable compromised terminal | Security admin |

These are custom application endpoints, not upstream Inji API names. Use OpenAPI specifications, service authentication (mTLS or scoped service tokens), schema validation, correlation IDs, rate limits and least privilege. Never accept a client-supplied `verified=true` or client clock as authority. Return 409 for conflicting state, 410 for expired sessions, 403 for unauthorised access, and stable error codes without sensitive data. Authenticate callbacks and bind them to the stored challenge. Handle retries without duplicate events.

## 10. Interfaces

- **Wallet:** employee card, issuer details, expiry, consent screen, local authentication, recovery guidance.
- **Kiosk:** site name, IN/OUT choice, dynamic QR, countdown, success/error, accessible instructions, automatic reset.
- **Officer portal:** personal attendance, missing punches, correction requests, approval status.
- **Supervisor portal:** team attendance, exception queue, approvals, official duty and leave context.
- **HR dashboard:** employee eligibility, reports, approved timesheets, exports and reconciliation.
- **Issuer console:** issuance approval, status, revocation and renewal, with separated duties.
- **Operations console:** terminal health, service status, audit and alerts.

## 11. Infrastructure and deployment

Separate development, UAT and production environments with independent keys, databases and credentials. Proposed hostnames (subject to DNS approval): issuer, verify, attendance and wallet-related services under an approved SIG domain. Expose only necessary HTTPS endpoints; keep SQL Server and internal services private. Use supported upstream deployment manifests, pinned image versions and dependency stores. Restrict outbound connectivity to required identity and status services. Configure trusted TLS certificates, DNS, NTP, reverse proxy limits, firewall rules, health checks and central logging. Manage kiosks with device management, kiosk mode, patching, remote disable and restricted browser access.

### Deployment checklist

- [ ] Review upstream releases, licences, supported credential formats and dependencies.
- [ ] Produce compatibility matrix for issuer, wallet, verifier and status mechanism.
- [ ] Provision environments, network segments, DNS, TLS and service accounts.
- [ ] Establish signing keys in approved KMS/HSM or protected key service; document rotation.
- [ ] Deploy Inji stack in development and verify end-to-end issuance/presentation.
- [ ] Deploy registry adapter, Laravel API, SQL migrations and frontend.
- [ ] Configure CI/CD, secret scanning, dependency scanning, SBOM and approval gates.
- [ ] Test database backup/restore and service rollback in UAT.
- [ ] Obtain security, privacy, HR and management approval before production.

## 12. Security, privacy and threat model

| Threat | Control | Residual consideration |
|---|---|---|
| Forged credential | Trusted issuer keys, signature and type validation | Key compromise requires incident response |
| Replay/screenshot | Single-use nonce, audience binding, expiry, atomic consumption | Live relay remains possible |
| Remote clock-in | Managed terminal, supervised location, proximity experiments | QR alone cannot establish presence |
| Shared/stolen phone | Holder binding, local authentication, revocation | Device sharing or coercion remains possible |
| Former employee | HR eligibility and status checks | Define status freshness and fail policy |
| Malicious issuer operator | Approval, RBAC, audit and segregation | Periodic independent review |
| Compromised kiosk | Device authentication, hardening, disable capability | Monitor anomalous events |
| Clock manipulation | Server time, NTP monitoring | Quarantine events during clock drift |
| Data leakage | Minimal disclosure, encryption, redacted logs, access reviews | Retention and export oversight |
| Service outage | Approved manual fallback, recovery runbook | Reconcile without backdating verified events |

Do not introduce central facial recognition or continuous location tracking. Complete a privacy impact assessment and threat model before pilot. Define retention with HR/legal, publish purpose and access rights, and separate attendance records from credential issuance logs. Status service outages should fail closed for verified attendance, with manual fallback; offline cryptographic validity alone cannot establish fresh revocation status. Audit key rotation, incident containment, revocation and recovery. Perform penetration testing and remediate critical/high findings before launch.

## 13. Implementation phases and gates

Indicative sequential estimate: 14–22 weeks, excluding procurement, approvals and upstream blockers. Estimates are planning assumptions, not commitments.

| Phase | Duration | Deliverables | Exit gate |
|---|---|---|---|
| 0 — Mobilise | 1–2 weeks | Charter, HR authority, privacy assessment, inventory, backlog, version matrix | Sponsor and HR approve scope |
| 1 — Proof of concept | 2–3 weeks | Inji dev deployment, employee schema, five test credentials, QR presentation, revocation test | End-to-end interoperable verification |
| 2 — Attendance MVP | 2–3 weeks | SQL schema, API, kiosk, dashboards, corrections, tests | UAT-ready secure MVP |
| 3 — Office pilot | 2–4 weeks | Managed terminal, officer onboarding, training, support, pilot report | Security and HR acceptance |
| 4 — Contactless R&D | 3–5 weeks | NFC/BLE prototypes, platform matrix, relay testing | Go/no-go for contactless rollout |
| 5 — Enterprise integration | 3–5 weeks | Approved HR export, multi-site controls, trust onboarding process | Operational handover and expansion decision |

### Detailed work packages

**Phase 0:** appoint owners; confirm employee source and identifiers; document current attendance rules; agree fallback, data retention and success criteria; review licences and deployment requirements; procure pilot tablet if needed.

**Phase 1:** configure issuer and identity provider; establish test signing keys; build HR test adapter; define credential configuration; issue test credentials to five consenting officers; test Android/iOS, holder binding, expiration, revocation and status outages; document version-specific integration contracts.

**Phase 2:** implement migrations, RBAC, device registration, session lifecycle, verifier adapter and idempotent attendance ingestion; build kiosk and portals; implement shift calculations, correction workflow, audit and reporting; create automated integration and security tests.

**Phase 3:** provision one managed entrance kiosk; enrol an approved cohort; run parallel manual attendance for reconciliation; train officers and supervisors; collect latency, failure and usability metrics; resolve defects; produce pilot evaluation and go/no-go report.

**Phase 4:** evaluate reader/tag options, Android and iOS restrictions, wallet changes and BLE transport; prototype with fresh challenge binding; test relay, replay and locked-phone behaviour; retain QR as baseline; document hardware costs and maintenance.

**Phase 5:** agree Aurion integration contract and authorised export fields; test reconciliation in UAT; introduce multi-site and delegated administration; formalise issuer onboarding and trust registry; hand over runbooks, source, infrastructure configuration and support responsibilities.

## 14. Testing and acceptance criteria

| Test | Expected result |
|---|---|
| Valid active employee IN/OUT | One committed event per session, correct site and server time |
| Expired/revoked/untrusted credential | Rejected; no attendance event |
| Wrong holder key, nonce or audience | Rejected |
| Repeated or concurrent callback | Exactly one attendance event |
| Expired QR or disabled terminal | Rejected |
| Inactive employee with otherwise valid credential | Rejected |
| Network/status outage | Clear failure, approved manual fallback |
| Phone loss and reissue | Old credential rejected; new credential works |
| Midnight/overnight shift | Correct local date and shift assignment |
| Leave, holiday and official duty | Correct exception classification |
| Unauthorised supervisor/report access | Denied and audited |
| Correction approval | Original event retained; adjustment auditable |
| Backup restoration | Data and service recovered within agreed targets |
| QR relay attempt | Residual risk documented and mitigations evaluated |
| Android/iOS accessibility | Supported devices and alternative workflow demonstrated |

Proposed pilot targets for approval: at least 95% successful eligible first-attempt presentations, p95 verification-to-confirmation under 5 seconds on office network (excluding user interaction), zero duplicate events in replay/concurrency tests, zero unresolved critical/high security findings, 100% reconciliation of approved pilot timesheets, and successful fallback demonstration. Measure denominators and test conditions explicitly. Targets are not measured results.

## 15. Operations and support

Define helpdesk procedures for enrolment, lost phones, expired credentials, failed clock-in and disputes. Monitor service availability, verification error rates, callback failures, terminal heartbeat, status freshness, certificate expiry, clock drift, database health and backups. Alert on abnormal issuance or repeated rejected presentations. Use encrypted backups with restore drills; proposed RPO 15 minutes and RTO 4 hours subject to infrastructure validation. Maintain incident response contacts, key compromise procedures, patch cadence and rollback instructions. During outage, use approved manual records with reason and supervisor approval; never label them cryptographically verified.

## 16. Resource and cost planning

| Item | Planning basis |
|---|---|
| Technical staff | Project lead, credential engineer, backend/DB engineer, frontend engineer, infrastructure/security and QA; roles may overlap |
| Pilot hardware | One managed Android tablet, secure mount, power/network, spare or fallback station |
| Hosting | Existing ICTS capacity subject to sizing and dependency review |
| Security | Key management, certificates, penetration testing and monitoring |
| Training | Officer onboarding, HR/supervisor training, helpdesk documentation |
| Contactless R&D | NFC reader/tag test kit and representative Android/iOS devices |
| Recurring costs | Support, device management, patching, hosting, replacements and audits |

Open-source licensing does not eliminate operational costs. Obtain local SBD quotations and confirm staff availability before approving a budget. No procurement prices are assumed here.

## 17. Risk register

| Risk | Likelihood / impact (initial estimate) | Mitigation | Owner |
|---|---|---|---|
| Upstream version incompatibility | M/H | Pin releases; phase-one compatibility gate | Credential lead |
| NFC unavailable on target devices | H/M | QR baseline; separate R&D gate | Digital Transformation |
| QR relay / buddy punching | M/H | Supervision, challenge binding, proximity research | Security |
| HR data mismatch | M/H | Reconciliation and stable identifiers | HR |
| Signing key compromise | L/H | Protected keys, rotation, revocation runbook | Security |
| Internet/power outage | M/H | Fallback, UPS assessment, recovery drills | Infrastructure |
| Privacy or labour concerns | M/H | Consultation, minimisation, appeals, policy approval | HR/sponsor |
| Limited team capacity | M/H | Prioritised MVP, explicit allocation, staged delivery | Project lead |
| Smartphone exclusion | M/M | Equivalent manual or staffed verification option | HR |
| Payroll integration errors | M/H | Read-only pilot, approved exports and reconciliation | Information Systems |

## 18. Expansion strategy

After pilot acceptance, establish a government trust registry with authorised issuer identifiers, signing keys, credential types, verifier permissions, status endpoints and incident contacts. Each ministry must have authority over its own credential claims. Consider asset handover, visitor passes, training certificates, building access and government service authentication as separate relying-party projects. Digital signatures and door access require additional policy and technical controls. Integrate MOSIP national identity or OpenCRVS only when authorised and when identity linkage, consent and data-sharing arrangements are defined. Do not reuse attendance records for unrelated surveillance.

## 19. Reference documentation and open decisions

Starting points (upstream documentation and current release capabilities must be checked during Phase 0):

- Inji documentation: https://docs.inji.io/
- Inji Certify: https://github.com/mosip/inji-certify
- Inji Wallet: https://github.com/mosip/inji-wallet
- Inji Verify: https://github.com/mosip/inji-verify
- Inji Web: https://github.com/mosip/inji-web
- MOSIP: https://www.mosip.io/
- OpenID Foundation specifications: https://openid.net/developers/specs/
- OpenCRVS: https://www.opencrvs.org/

Open decisions: official project name; HR authorisation and source interface; credential format and status interoperability; approved domains and key management; wallet branding and distribution; attendance policy and retention; pilot cohort; infrastructure sizing; budget; NFC feasibility; Aurion integration contract. These decisions require stakeholder approval. This plan is a proposed design, not a tested deployment or verified release-specific installation guide.

## 20. Immediate next steps

1. Approve the project charter and nominate technical and HR owners.
2. Establish a development environment and confirm Inji compatibility.
3. Create a minimal employee credential and issue to five test officers.
4. Demonstrate verified QR presentation and one committed attendance event.
5. Review security, privacy and usability findings before expanding the pilot.

**Guiding principle:** Build reusable government digital trust infrastructure, with smart attendance as its first practical application.
