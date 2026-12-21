# Roles, permissions and verified identity cutover

This plan is an operational acceptance gate, not a deployment instruction. Do not merge
either draft, dispatch a production deployment, change real accounts, or run migrations
against live college databases until the paired release has been reviewed.

## Phases

1. **Authorization integrity:** College360 exclusively controls roles and permissions;
   explicit revocations stay revoked. Changes have actor and before/after audit records.
2. **Identity isolation:** AuthCentral proves a stable institution-scoped identity using
   the short-lived, state-bound, single-use verified identity endpoint. Sign-in is not
   account provisioning; the provider cannot grant College entitlements.
3. **Institutional reconciliation:** read-only inventories classify cases. An explicitly
   linked active student and matching email create a review candidate, not proof of
   entitlement or identity. Local password + independent provider proof is required for
   eligible self-linking; staff/privileged linking needs separate System review.
4. **Paired acceptance and release:** complete the subphases below before returning to
   unrelated work.

| Subphase | Deliverable | Exit condition |
|---|---|---|
| 4A | Activation gate, conservative read-only checks, retired legacy connection workflow | Local gate/authorization/compatibility tests pass |
| 4B | Paired College360 and AuthCentral staging using synthetic accounts | Actual HTTPS SSO including login initiation, callback, replay rejection, mismatch/revocation and local fallback; MFA and forced-password-change paths; credential/password-sync and canteen flows where installed |
| 4C | Per-institution reconciliation and cutover readiness | Approved intended-SSO roster and explicit regular-only exceptions, independently reviewed privileged identities, institutional domain/CA checks, tested backups and rollback runbook |
| 4D | Approved pilot and wider release | No active exams; post-deploy synthetic and agreed account checks; no entitlement drift; institution sign-off |

## Link-only mode (staging first)

Use separate test databases with synthetic accounts and matching stable identity namespaces.
Set `AUTH_METHOD=authcentral`, `AUTHCENTRAL_SSO_SIGNIN_ENABLED=false`,
`PASSWORD_SYNC_ENABLED=false`, `AUTHCENTRAL_REGISTRY_ENABLED=false` for the pilot.
Keep `AUTHCENTRAL_IDENTITY_REVIEW_ENABLED=false` except for a specifically authorized
identity-review exercise. Set the explicitly verified provider HTTPS login and
`/api/v1/college/sso-identity` endpoint, the local HTTPS application URL,
and the exact callback allowlist on the provider. Use genuine CA verification.
Do not infer identity namespace from the current domain; retain it through domain changes.

The SSO login button and SSO error hint are hidden while the sign-in gate is off.
Local login remains visible in all supported themes even when branding would previously
hide it. The callback rejects an in-flight general sign-in after the gate is disabled,
before contacting the provider. Separately initiated, locally authenticated linking
still requires the existing dual-proof/independent-review validations. This gate does
not switch the canteen authentication provider or enable password sync/registry.
A regular-auth institution does not enable AuthCentral SSO simply by setting the SSO
flag. It does not need provider review or a provider database.

## Read-only preflight

Run only in the intended deployment context with approved read-only provider access:

```sh
php artisan authorization:inventory --include-provider --json
php artisan authorization:cutover-readiness --json
php artisan authorization:identity-candidates --json
```

The readiness command checks pilot flags, stable namespace, HTTPS provider origin and
contract path, college origin, CA-file availability, local-login visibility after
activation, at least two System accounts, and aggregate identity coverage. It does not
probe the HTTPS endpoint, test credentials, demonstrate reviewers' independence, or
grant release approval. It emits no individual identities, role assignments, secrets,
or environment values. Nonmatching or unbound accounts conservatively block the report;
some may be legitimate regular-only accounts. Do not link or restore them merely to
make the count pass. Determine and document the approved roster and exceptions
separately. Even a successful exit reads `manual_acceptance_required`, not ready-to-deploy.
The report is point-in-time and cannot replace live acceptance.

The **identity-candidates** command can run before an issuer namespace has been
approved. It performs read-only queries across the local and explicitly configured
provider database, returning **counts only**: unique active, email-verified matches,
ambiguous or otherwise unverified email matches, missing provider emails, and
existing complete/partial binding fields. It neither extracts account lists nor
links users, and an email match is *never* proof of ownership. This bounded
point-in-time analysis is useful for estimating the manual reconciliation workload;
the institution must still approve the identity roster and verification process.

## PNMTC legacy workflow hold

The older manually dispatched `deploy-authcentral-pnmtc.yml` and direct
`configure-pnmtc-authcentral.php` script are intentionally blocked in this draft.
They hard-coded the historical domains, rewrote the legacy identity endpoint and
rotated the shared service key. A replacement needs explicit reviewed current
hostnames, stable namespace, provider revision, callback, local account readiness,
separate credential-service acceptance, and recovery plan. Do not use the old workflow
to bypass this hold. Normal production deployments may trigger on merge; keep drafts
unmerged until a specific rollout window is approved.

## Required evidence and rollback

- Compare both applications' exact revisions and migration compatibility. Preserve
  private consistent backups of databases/configuration, and rehearse restore on staging.
- Prove verified account sign-in retains its exact local roles, direct permissions and
  password hash. Prove revoked roles remain revoked after repeated sign-ins.
- Prove wrong state, replay, mismatched/inactive provider identity, missing binding and
  provider outage do not authenticate or auto-link. Test local login, student exam
  access, exam submission, MFA and password reset; do not simulate failure on live exams.
- Verify role candidate decisions and privileged link approvals using separate System
  users; never bulk grant staff/admin roles from an email match.
- In a pilot, preserve local login and disable general SSO on any failed acceptance
  check. Keep old sessions, emergency local access and service contracts in view.
  Rollback must not restore the insecure email-only identity logic or overwrite
  newer exam responses. Stop, assess, and recover using the reviewed release-specific plan.
- Activate `AUTHCENTRAL_SSO_SIGNIN_ENABLED=true` only after written acceptance for the
  particular institution. Registry publication, password sync and canteen service
  configuration are separately gated and tested. No tasks in this plan authorize
  changing production accounts or settings.

## Phase 4B — paired acceptance evidence (2026-12-17)

- Phase 4A CI passed at `4385d554`. Both isolated worktrees were booted on the
  Fedora development machine with new random disposable MySQL schemas, an
  ephemeral loopback HTTPS certificate, separate database-backed sessions,
  real HTTP login forms/CSRF, and verified server-to-server HTTPS. The harness
  starts/stops only its own PHP processes and removes only the databases it created.
- Repeat with locked dependencies in isolated worktrees (no .env or cached
  production configuration). Supply the path to the AuthCentral draft and the
  isolated Podman acceptance MySQL container:

  ```sh
  python3 tests/Support/paired-authcentral-smoke.py \
    --authcentral /path/to/isolated/authcentral \
    --mysql-container college-auth-acceptance-1215
  ```

- 28 actual paired HTTP/HTTPS checks passed: verified staff and repeated revoked
  account login; callback and provider credential replay; wrong state, inactive,
  mismatched and unbound identities; provider TOTP and College-local TOTP/recovery
  code challenges; forced password change; student dual-proof self-link; preserved
  local roles/direct grants/password hashes, verified canteen login and session,
  rejection of unbound canteen identity, credential-change webhook and local
  fallback; in-flight provider failure and revoked roles unchanged during outage.
  The harness tests HTTP forms and their security contract, not visual rendering
  or JavaScript behavior in a browser, production DNS/TLS, or real exam submission.
- Corrected both custom College login paths to enforce confirmed local MFA via
  Fortify's existing challenge before establishing a new session. AuthCentral's
  MFA challenge page now uses the same existing authentication layout as login;
  the actual challenge page loads and token issuance follows TOTP/recovery proof.
- Local isolated College authorization/reconciliation suite: 38 tests / 328 assertions.
  Compatibility and script safeguards: 17 tests / 48 assertions (four overlapping
  tests). AuthCentral contract: 5 tests / 37 assertions (existing PHP 8.5 PDO
  deprecation notices).
- **Release blocker**: the current canteen eligibility rule excludes students,
  mandatory-reset accounts and confirmed local MFA accounts, but accepts a
  verified roleless non-student account. This was reproduced on real paired
  HTTP. The smoke harness deliberately exits nonzero after all core checks
  if this boundary is still permissive. Existing tests explicitly permit
  roleless canteen access, so do not silently change production attendant
  permissions. Recommended remediation: require an explicit canteen-use
  permission, assigned through an approved per-institution attendant roster;
  validate existing tokens and revoke access upon removal of the permission.
  Obtain the policy decision and implement/test it in the draft before 4B
  acceptance. Do not auto-grant the permission by matching an email or assuming
  that all non-students are staff.
- No production credentials, role changes, configuration, databases or exams
  were touched. Production pilot, MFA-aware linking for existing protected accounts,
  actual exam acceptance and per-institution readiness remain outstanding.

### Phase 4B.1 — canteen entitlement remediation (2026-12-17)

The approved policy requires the explicit local web-guard permission
`canteen.access` (direct or inherited). The migration defines it without
granting it to existing accounts. Login and every protected canteen API
request check this permission in addition to existing student, MFA and
mandatory password-change restrictions. Existing bearer tokens cannot
authorize requests after permission removal. Before rollout, each institution
must approve its attendant roster and assign access through audited local
administration; do not automatically grant it to staff or administrators.
Offline device behavior remains subject to separate operational acceptance.

Paired disposable MySQL HTTPS acceptance passed all 30 checks, including
roleless denial and existing-token denial after revocation. The subsequent
fresh MySQL canteen regression suite passed 59 tests / 247 assertions after
explicit permission cache invalidation was added to the migration.
Browser/JavaScript, examination acceptance and institutional rollout remain
pending. No production changes were made.

### Canteen revocation follow-up (2026-12-17)
Isolated MySQL acceptance: 40 tests / 271 assertions passed, including separate-process concurrent login versus direct and role-wide revocation. The paired HTTPS harness passed 30 checks, including permanent token invalidation after restoration. Default role seeding excludes explicit canteen access. CI includes CanteenSessionTest. No institutional roster grants or production changes were made. Remaining gates include browser user editing, privilege boundaries, exam acceptance, institutional readiness and coordinated deployment.

### Browser authorization acceptance (2026-12-17)
Chromium against disposable MySQL and loopback HTTPS: 40 distinct checks passed (18 route boundaries, 3 role editor, 2 user editor, 3 escalation prevention, 14 specialist role boundaries). Finance Manager retains finance payments; IT Manager retains offices and exam devices; both are denied authorization administration. Temporary browser harnesses were used; exam browser acceptance remains outstanding.

### Examination browser acceptance (2026-12-17)
The isolated examination regression suite passed 50 tests / 485 assertions.
Chromium with external requests blocked passed actual synthetic student login,
answer selection, reload recovery, confirmation and submission redirect to
the examination login. Disposable MySQL verified one response, score 1 and
a completed session. The external Bootstrap dependency blocked confirmation
until the examination layout was switched to locally vendored Bootstrap
5.3.6 CSS and JS (MIT license included). Other optional external assets
remain. Temporary browser harnesses were used; this does not certify SEB,
offline synchronization, auto-submission or all examination configurations.
No production changes were made.

### Phase 4C preliminary production baseline (2026-12-17)
Read-only aggregate transactions against verified current College deployments:
PNMTC: 1,603 users, 354 roleless (352 explicitly linked non-active students,
2 without explicit student link), 7 distinct privileged accounts, 4 System
assignments, 19 direct permission assignments, authentication method authcentral.
MHTIA: 1,348 users, zero roleless, 4 distinct privileged accounts, 1 System
assignment, 1 direct permission assignment, authentication method regular.
Neither institution had privileged Student-role overlap, stable identity
binding columns or the new authorization audit tables. No active linked
roleless student recovery candidates were found by the preliminary classifier.
Do not infer historical revocation intent from current status. The two
unlinked accounts require individual review. MHTIA lacks the two-System
reviewer prerequisite for privileged SSO linking; do not grant extra
privileges merely to satisfy that prerequisite at a regular-auth institution.
DNSA remains in the intended code rollout but SSH authentication was not
established; its migration/backup/rollback safety checks remain outstanding.
PNMTC legacy AuthCentral continuity must be explicitly resolved before release:
the new SSO gate defaults off, so preserving existing authentication method
alone does not guarantee continued provider sign-in. No production changes
were made. Institutional approval, roster review and rollout remain pending.

### All-institution schema preflight (2026-12-17)
DNSA SSH access verified using the existing RSA identity and strict host-key
checking; current portal release 53. Read-only inventory: 24 users, zero
roleless, 2 distinct privileged accounts, 1 System assignment, 2 Super Admin
assignments, 1 Administrator assignment, zero direct permission assignments,
zero privileged Student-role overlaps; regular authentication.
All three institutions report MySQL 8.0.46 and no existing target audit/review
tables, identity columns, role description column, canteen.access web
permission or recorded migrations in the inspected new migration ranges.
This is a schema collision preflight, not a populated-database migration
rehearsal or a backup/restore verification. PNMTC SSO continuity and attendant
entitlements remain release blockers. No production changes were made.

### Populated database rehearsal (2026-12-17)
Four private workstation backups (PNMTC, MHTIA, DNSA and AuthCentral)
passed gzip and SHA-256 verification and isolated restoration. All three
College databases passed nine additive migrations, rollback and reapplication.
Sorted row-stream SHA-256 comparisons matched for model_has_roles,
model_has_permissions, role_has_permissions, exam_sessions,
exam_session_questions and user ID/password pairs at every stage.
AuthCentral restored 1487 users and reported no pending migrations.
The rehearsal used MySQL 8.4, not production 8.0.46. Rollback tests did
not cover newly accumulated authorization logs or bindings; prefer a
compatible application rollback retaining additive schema. No live changes.


## PNMTC scoped link-only pilot and local recovery

While general SSO is disabled, configure `AUTHCENTRAL_IDENTITY_LINK_PILOT_USER_ID`
only for the independently verified local pilot account and enable
`AUTHCENTRAL_IDENTITY_REVIEW_ENABLED` only for this limited review. All other
accounts are denied initiation and completion. Pilot links (even Student
accounts) must be reviewed by a different System account; no automatic linking.
Do not enable general SSO after the link alone.

Local self-service recovery in AuthCentral institutions is separately opt-in
(`AUTHCENTRAL_LOCAL_PASSWORD_RECOVERY_ENABLED=false` by default). It requires a
reviewed `AUTHCENTRAL_LOCAL_PASSWORD_RECOVERY_ROSTER` of exact local `id:email`
pairs, local email verification, ordinary Staff or explicitly active linked
Student role and no privileged/direct grants, MFA enrollment, incomplete or
complete provider binding, or mandatory password reset. Keep the roster empty
unless approved. Privileged/MFA-protected or bound accounts require independently
verified administrative recovery; do not bypass MFA or auto-link accounts.
Test local recovery, regular login, forced password change and email delivery
with authorized accounts before suspending synchronization.

`PASSWORD_SYNC_ENABLED=false` now gates both the incoming webhook and direct
College-to-AuthCentral database bridge, including forced password changes and
administrative resets; the database setting continues to be respected. Disable
the provider's outbound password webhook during the pilot separately; preserve
its key securely. No credential hashes should be copied between apps during
the pilot. Passwords changed locally and at the provider can differ until
a reviewed resynchronization plan is accepted.
