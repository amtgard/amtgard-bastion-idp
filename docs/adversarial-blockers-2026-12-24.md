# Adversarial blockers — IDP fixes (2026-12-24)

Verdict: DO NOT DEPLOY prod IDP until fixed or gated. Gamma only.
Each fix has a negative test.

1. Consent bound to stored user/client/scope: approval form renders
   the stored authorization request (client, scopes), callback is
   the fixed resume path, and the approval flag is a binding
   (user+client+scopes+redirect) checked at authorize — approving
   one flow cannot consent another. Request-supplied client_id/
   scope/callback on /oauth/approve are ignored.
2. Session user == request user throughout authorize/claim/
   approve: a session switch mid-flow rebinds the stored request
   to the session user and clears approval; approve refuses a
   mismatched stored user; claim acts only for the session user.
3. Refresh-token claim policy + revocation: refresh validation
   denies (as revoked) when the client requires a username claim
   and the token's user has none or the mirror diverges; admin
   rename revokes the user's refresh tokens.
4. Synthetic seed refuse existing client/user: existing user/client
   converge only when already synthetic-marked; password >=16,
   client secret >=32 alphanumeric; env+issuer gate unchanged.
5. Redirect URI backslash handling: RedirectValidator rejects any
   backslash/control/whitespace trick; client redirect URIs are
   validated at registration/update and filtered at read.
6. Claim compensation predicates: compensation deletes/restores
   only rows still owned by the expected user/status; mirror
   writes are verified; tombstone/restore carry owner predicates.
7. Registry serial monotonic (atomic increment, unchanged),
   status_reason required+recorded on create-with-status and
   transitions; JWS typ/aud strict on registry verifier (crit/
   jku/x5u rejected, duplicate domains rejected, suspended/removed
   require status_reason) and bearer validators (registry/id-token
   confusion rejected: typ, jti, aud checks).

## Verification (2026-12-24)

Relevant unit subset in gamma container (PHP 8.4, vendor from gamma,
source from this branch): 283 tests OK. Full unit suite in that
harness: 1377 tests, 27 errors + 2 failures, all harness/env
(missing .env in the copied tree, BuildInfo version files) except
M5 approve-logging, fixed after the run. Integ suite not run:
needs live app + DB; run on gamma before any prod rollout.

Prod gates still open: push main 18f9633 (GitHub creds, Noah);
audit existing client redirect URIs (read filter drops invalid
http/custom-scheme URIs); gamma synthetic reseed needs password
>=16 / secret >=32 rotation; legacy-name arbitration + claim
window; registry governance + dedicated signing key.
