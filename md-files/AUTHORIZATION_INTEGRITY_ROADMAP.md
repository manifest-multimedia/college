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

## Phase 2 — AuthCentral identity and synchronization boundaries (next)

- Exercise genuine staged SSO, regular auth and password/reset flows for an isolated institution. Verify stable external identity before binding an existing account; never bulk-match or recover access solely by email. Review email-based account-linking paths and privileged accounts separately.
- Integrate the verified identity binding primitive into the supported SSO flow; define what occurs on missing, unbound or conflicting identities.
- Ensure outbound role projection is restricted to the correct institution and application, retains other applications' assignments, and is not implicitly triggered by credential-only operations. Review remote synchronization after commit, ordering, retry/failure handling, rollback and outages.
- Review and restrict non-runtime/demo/bootstrap authorization writers and any seed or maintenance scripts. Do not use testing/demo account commands in production.
- Acceptance: no entitlement mutation on repeated logins, password resets, service outages or remote identity mismatch; no cross-tenant changes. Document migration and rollout compatibility for regular authentication.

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

**Resume point:** Phase 2 after review of the Phase 1 draft and its automated results; no changes to live role assignments or exams during this phase.
