# PNMTC AuthCentral deployment ownership

AuthCentral is deployed from manifest-multimedia/authcentral, not College360. Native automatic deployment was accepted on 2026-12-18 (release 42, revision c0d953c). Use the AuthCentral repository's CI, deployment, rollback and backup recovery procedures. Do not run the former cross-repository deployment or rotate service keys as part of routine releases.

The legacy environment configuration helper is retained for its existing unit tests and historical recovery reference; it is not a routine deployment step. Do not execute it against production without a separately approved configuration change. College360 production deployment workflows and shared credentials remain unchanged.
