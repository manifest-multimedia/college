# Authorization integrity — delivery and resume plan

**Priority:** finish roles and permissions before resuming exam improvements. PR #19 is the existing authorization draft; do not merge or deploy until the release gates below are satisfied. Current exam changes are integrated from master rather than replaced.

## Phase 1 — Local entitlement authority and safe administration

- Reconcile the existing draft with current master.
- Retain College360 roles and direct permissions through regular and AuthCentral sign-in; authentication does not repair an existing account's access.
- Preserve access on password resets, student import/relink and student ID synchronization. Only initial account provisioning grants the Student role, with audit history. Recovery is an explicit separate operation.
- Audit role/user updates and definitions of permissions. Require System for permission definition changes; reject changes to assigned permission names/guards and deletion of assigned permissions. Protect administrative role names and the last System assignment.
- Reject stale editors, invalid selections and delegated privilege escalation; use transactional lock-based updates and rollback on failure.
- Validate fresh isolated MySQL installation, authorization tests (including concurrent access changes), and exam regression tests. Do not interpret synthetic tests as live acceptance.

**Phase 1 evidence (2026-12-16):** fresh isolated MySQL 8.4 migration passed; 20 authorization tests / 143 assertions and 75 exam regression tests / 583 assertions passed. No production database or live accounts were modified. The combined draft still needs Phase 2–4 acceptance.

## Phase 2 — AuthCentral identity and synchronization boundaries (implemented in draft)

**College PR #19 and companion [AuthCentral PR #1](https://github.com/manifest-multimedia/authcentral/pull/1). Do not merge or deploy independently.**

- College SSO now requires an explicit provider namespace, a stable external ID bound to the local account, matching current email and active remote identity. SSO does not provision a College account, infer entitlement, import role claims or accept a remote password field. Unknown, conflicting and inactive identities fail closed.
- Initiate SSO with a session-bound expiring state; AuthCentral issues a short-lived, state-bound, one-time credential, consumed through the dedicated HTTPS identity endpoint. Legacy generic provider tokens are not accepted by College.
- Eligible locally signed-in students may explicitly link via `/authcentral/link` after confirming their current College password and signing in to AuthCentral with verified matching email. This requires exactly one active, explicitly linked student record, only the Student role, no direct grants, no mandatory password change or locally confirmed MFA. The binding is audited. Staff, privileged, MFA, missing/ambiguous and historic accounts require review; never bulk bind by email. Regular auth remains local.
- Password events carry stable ID and issuer, run after commit, verify the remote current password and active matching identity, and cannot write role assignments. Stale, wrong-issuer or unbound requests are rejected. Outbound sync locks the current local identity/password and bound remote account; calls with pending local transactions or superseded passwords are skipped. No plaintext retry queue. Partial provider outages require a fresh, approved credential retry; do not silently report remote success.
- AuthCentral's Spatie role assignments are global. College deliberately stops all such writes, including the legacy command and credential-triggered projection. Definition registry publication is opt-in, scoped by a unique application identifier, off by default, and after commit; leave it off until receiver key isolation, ordering and retry behavior are independently reviewed.
- Existing account reuse in student imports, student-ID sync and password reset cannot establish an account link solely from an email match. Legacy demo commands refuse production environments. Regular institutions do not call AuthCentral for credentials.
- Phase 2 automated results (2026-12-17): isolated MySQL 24 authorization tests / 191 assertions; 12 authentication/canteen/regular compatibility tests / 35 assertions; 75 exam regression tests / 583 assertions. AuthCentral isolated SQLite 4 contract tests / 26 assertions and 9 credential tests / 34 assertions passed (existing PHP 8.5 PDO deprecation notices). Both repositories need current CI and real staged integration, including MFA, before release.

### Coordinated deployment gates (not performed)

- Existing SSO accounts are **not automatically bound**. Obtain verified ID inventory and binding approvals before cutover. Existing routine email-only remote provisioning is disabled; provide a reviewed admission/provisioning procedure in Phase 3.
- Configuration must match per institution: `AUTHCENTRAL_IDENTITY_NAMESPACE` on College and `COLLEGE_IDENTITY_NAMESPACE` on AuthCentral (stable across hostname changes); explicit HTTPS `AUTHCENTRAL_API_URL=https://<approved-auth-host>/api/v1/college/sso-identity`; provider `SSO_ALLOWED_CALLBACKS` allowlists actual College callback(s); configured TLS/CA, matching credential-sync key/URL, institution-specific DB access. Do not assume a domain is renewed. Retain regular authentication.
- Existing PNMTC configuration automation still writes the legacy `/api/user` endpoint and old hostname. Do not run its cutover workflow or enable registry publication until the Phase 4 deployment script has been reviewed and updated for the actual active domains and approved identity inventory.
- Verify genuine paired staging SSO, repeated login, revoked roles, active/inactive users, MFA login, credential reset, stale/replayed events, provider outage, concurrent changes, browser-based student linking, and rollback. No automatic recovery of historical access.

## Phase 3 — Institutional reconciliation (read-only first)

- For each institution, audit roleless and inconsistent accounts and verify explicit student links, active status, existing direct permissions, recent access history and institutional ownership.
- A missing role is not proof that access is owed. Prior intentional revocation, historical unknowns, ambiguous identities and staff accounts require manual review.
- The draft includes System-only audited individual recovery and preview-bound, atomic batch recovery (maximum 25 accounts). Validate a review preview and obtain operator approval before any production correction; do not bulk-grant roles on login or import.
- Export institution-specific before/after summaries without passwords or sensitive data. Stop if the reviewed preview becomes stale.

## Phase 4 — Release, acceptance and monitoring

- Final application-security review and owner approval; confirm CI checks, existing-database migration, backups, migration/rollback plan and institution-by-institution readiness.
- Validate permissions matrix for System, Super Admin, Administrator, IT Manager, Lecturer, Student, finance and restricted users in browser; verify concurrent edits, cache invalidation, protected accounts, audit trails and existing direct/inherited permissions.
- Deploy to an approved pilot only outside active examinations with rollback available, then verify entitlement persistence after regular and SSO login, credential reset and remote outage. Continue rollout only after pilot acceptance. No production role repair or migration is authorized by a local test run.
- Record institution readiness, acceptance dates, release SHA, outstanding corrective actions and operator approval.

## Parked exam work — resume after authorization acceptance

- PR #25 (live invigilation improvements) is merged into master; verify deployment status independently.
- Complete synthetic exam acceptance in both Safe Exam Browser and ordinary browsers for institutions that do not mandate SEB. Exercise offline answers, network interruption, browser closure/reopen, server-side autosubmission and recovery, timer/extra-time correctness and duplicate/late submissions.
- Validate parallel submissions, durable server acknowledgements, reconciliation of local and server records, invigilation dashboard accuracy and resource usage. Never load-test active production exams without scheduling and explicit approval.
- Review historical Family Planning discrepancies without inventing missing answers; preserve evidence and obtain institutional approval for any correction.

**Resume point:** Phase 3, read-only institution identity and role reconciliation, after review of both drafts and automated results. Phase 4 includes staged real paired integration, deployment configuration review and owner acceptance. No live role assignments, credentials, configurations or exams were changed.
