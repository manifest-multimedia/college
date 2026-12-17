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
