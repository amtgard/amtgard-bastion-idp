# Milestones — Identity registry (username + host)

**Design:** [design.md](./design.md) · **Upstream:** Rhorho `docs/m0/07` §5–§8
**Authorization:** propose + implement + deploy **gamma (idp-dev) only, never
prod** (Noah, 2026-12-23). No milestone touches prod or CrowdSec.

Stacked branches, one commit per milestone, FF-only to main. Each milestone:
plan → code → gates → dispatcher independently re-runs gates → next branch
stacks on the previous tip. Gates every milestone unless noted: `composer
test`, Infection on touched files (95/80 thresholds not lowered; new code
fully covered; decision branches log + assert), `composer integ` when
HTTP-visible, `composer stan` on touched code.

| # | Branch | Scope | Depends on |
|---|---|---|---|
| M0 | `stack/identity-registry-m0-design` | This design + checklist (docs only) | — |
| M1 | `stack/identity-registry-m1-username-claim` | Username registry core | M0 |
| M2 | `stack/identity-registry-m2-authorize-gate` | Claim-before-provisioning gate | M1 |
| M3 | `stack/identity-registry-m3-approve-idempotent` | Approve double-submit fix | M0 (independent; may land first) |
| M4 | `stack/identity-registry-m4-host-registry` | Host table + admin CRUD + audit | M1 (audit table) |
| M5 | `stack/identity-registry-m5-registry-document` | Signed registry document endpoint | M4 |
| M6 | `stack/identity-registry-m6-primary-home` | Primary-home preference | M4 |
| M7 | `stack/identity-registry-m7-synthetic-gate` | Synthetic seed + headless gate script | M2, M5 |
| M8 | `stack/identity-registry-m8-gamma-deploy` | Gamma deploy + verification (runbook; code only if fixes needed) | M1–M7 merged |

## M0 — Design (this branch)

- [x] Inspect IDP: `users.username` (exists, unwritten, no unique index),
      `preferred_username` issuance (`OidcClaimFactory` → id_token +
      profile-scoped userinfo), profile UI, management/admin
      (`LocalAdminUserMiddleware`/`UserAuthority`, clients + `is_dev`),
      Phinx migrations, ES256/JWS signing (`AmtgardIdpJwt` +
      `OAuthKeyMaterial` + `JwksFactory`), approve double-submit paths,
      unit/integ harness.
- [x] Read Rhorho `docs/m0/07` §5–§8 at main `45c16d1`.
- [x] Write `design.md` + this checklist. Docs gate only; no code.
- [ ] Dispatcher re-runs docs gate; FF merge.

## M1 — Username registry core

- [x] Read-only audit script for existing `users.username` (non-empty,
      case-insensitive duplicates, invalid per design §3.2, reserved
      collisions); run on gamma, record output in branch log.
- [x] Verify AARO `Database` transaction support; record decision
      (transaction vs compensating action, design §3.1).
- [x] Migration: `username_claims` + `registry_audit_log`; reserved-name
      seed (design §3.2); legacy backfill rule (valid+unique+non-reserved ⇒
      `claimed`/`legacy`, else unclaimed + reported, never suffixed).
- [x] `UsernameRegistry` service: normalize/validate, availability
      (collapsed `unavailable` reason), claim (race-safe insert, mirror to
      `users.username`, audit), admin rename (tombstone + claim + mirror,
      reason required), reserve/release.
- [x] Routes: `GET /resources/profile/username`,
      `GET …/username/availability` (session auth + throttle),
      `POST …/username` (CSRF); profile card in `profile.twig`.
- [x] Management: `GET /management/usernames` (search/list),
      `POST /management/usernames/{username}/rename`, reserve/release —
      admin + CSRF.
- [x] Claims: `preferred_username` whenever claimed (id_token + userinfo,
      not profile-gated); add to authorization JWT `baseClaims`; `orkuser`
      documented deprecated-alias (design §3.5).
- [x] Unit: validation matrix, claim races/conflicts, rename/tombstone,
      reserved, scoped-claims change, decision-branch log+assert.
      Integ: claim flow, availability, userinfo/id_token claim, profile UI,
      non-admin denied on management routes, reseeder purges registry rows.
- [x] Gates: test + Infection touched + integ + stan. One commit.

### M1 branch log (2026-12-24, `stack/identity-registry-m1-username-core`)

- Branch name per dispatcher task (`-username-core`), stacked on M0
  `d96b14b`; table above keeps the design-time name.
- Gamma read-only legacy audit (SELECT counts only, in the gamma app
  container; no deploy): `total_users=0, non_empty=0, duplicates=0,
  invalid=0, reserved_collisions=0, username_claims_table_present=false`.
  Backfill is a no-op on gamma as-is. Script:
  `bin/audit-legacy-usernames.php` (+ `LegacyUsernameAudit`).
- AARO decision: `amtgard/active-record-orm` 1.7 `Database` exposes only
  `__set`/`execute`/`clear` — **no transaction API**. Claim/rename use
  insert-registry-first + compensating action (design §3.1): mirror
  failure deletes/restores the registry row, audit row records the
  compensation, compensation failure logs audit-critical.
- Reserved rows govern availability (seed is data, not a code blocklist):
  admin release of a reserved row makes the name claimable again.
  Release deletes the reserved row (enum has no `released` status);
  audit log keeps the record.
- `registry_audit_log.details` is `text` holding JSON (not MySQL `json`
  type) for MariaDB/MySQL portability.
- Authorization JWT `preferred_username` is `null` when unclaimed
  (baseClaims shape); id_token/userinfo omit the claim when unclaimed.
  `orkuser` unchanged deprecated alias of the same mirror column.
- id_token: `OidcIdTokenResponse` re-adds `preferred_username` after the
  ClaimExtractor scope filter (identity claim, not profile-gated);
  userinfo scoped-claims likewise. Integ caught the profile gating.
- Availability JSON includes the normalized `username` echo in addition
  to `{available, reason}`.
- Profile card reads the `users.username` mirror (registry is
  authoritative; mirror written in the same operation).
- Gates (hal9k scratch + isolated integ container on :37081 against the
  integ DB/Redis; gamma app container untouched, no deploy/push):
  unit 1221 tests green (baseline M0: 1169), new-code line coverage
  100%, phpstan clean, psalm touched-files only pre-existing magic
  property/method noise, Infection touched 1164 mutants covered MSI
  94.79% (thresholds 80/80 not lowered), integ new 3/3, full integ
  93 tests with 4 docker-CLI-in-runner isolation failures
  (mailbox/PVH/ProdDi helpers shell out to `docker exec`).
- Migration verified on integ DB: tables + 32 reserved seed rows;
  legacy backfill claimed a valid legacy name (`legacy-one`,
  source `legacy`, mirror normalized, audit row). Duplicate/invalid/
  reserved clearing covered by unit audit tests, not DB-verified.
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy is
      M8, not M1.

## M2 — Authorize gate (claim before provisioning)

- [x] Migration: `clients.requires_username_claim` boolean default false;
      admin client form checkbox (pattern: `is_dev`).
- [x] `OAuthAuthorizeAction`: authenticated + client requires claim + user
      unclaimed ⇒ redirect to claim page, resume `/oauth/authorize` after
      claim with session auth request intact. Claimed users and unflagged
      clients unaffected.
- [x] Unit + integ: gated client blocks unclaimed, claim resumes to
      approve/finalize with code+state; ungated client unchanged;
      `prompt=none` + unclaimed + gated ⇒ error redirect, no HTML
      interstitial (decide error code in branch log, assert it).
- [x] Gates as above. One commit.

### M2 branch log (2026-12-24, `stack/identity-registry-m2-authorize-gate`)

- `prompt=none` + gated + unclaimed ⇒ 302 to the client redirect URI with
  **`error=interaction_required`** (OIDC: user interaction is required and
  `prompt=none` forbids it), `state` preserved, auth state cleared like
  `login_required`/`consent_required`. The gate runs after authentication
  and before the consent check, so `interaction_required` precedes
  `consent_required`, and it also precedes finalize when approval was
  already recorded — no code is ever minted for an unclaimed user on a
  gated client. Asserted in unit + integ.
- Interactive gate: 302 to `/resources/profile/username?return=/oauth/authorize`;
  the serialized auth request stays in session and claim state is read
  fresh from `UsernameRegistry` on resume (the serialized user entity
  predates the claim). Claim page claimed-state gained a Continue link
  when a return target is present (back-button/race resume).
- Every gate branch logs `oauth authorize username claim gate` with
  `outcome` ∈ `not_required|claimed|redirect_claim|interaction_required|client_record_missing`
  and is asserted. Missing client record (League already validated the
  client) logs a warning and falls through to consent, mirroring the
  approval check's existing treatment. The client record is fetched once
  and shared with the approval check.
- Admin toggle only: create/update in `ManagementController` (audit log
  carries the flag), column + checkbox in `clients.twig`; the operator
  view shows it disabled and `ClientAccessController` never writes it.
  Entity default `false`, so existing builders/clients are unaffected.
- Gates (hal9k scratch + isolated integ container on :37082 against the
  integ DB/Redis; gamma app container untouched, no deploy/push):
  unit 1233 tests green (M1: 1221; +8 gate, +4 management), phpstan
  clean, psalm touched-files only pre-existing AARO magic-method noise
  (new getter/setter lines are the same class as their neighbours), Infection touched 434 mutants, mutation code coverage 100%,
  covered MSI 94.93% (thresholds 80/80 not lowered; all 22 escaped are
  pre-existing `ClientAccessController` lines, none in new code),
  integ new 5/5, full integ 98 tests with the same 4 docker-CLI-in-runner
  isolation failures as M1 (mailbox/PVH/ProdDi). Migration verified on
  the integ DB; gated fixture client seeded with the flag set.
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy is
      M8, not M2. Setting the flag on gamma Rhorho Flarum/MAS clients
      happens at M8.

## M3 — Approve idempotency (independent of M1/M2)

- [x] Verify Redis-session locking behaviour; record in branch log.
- [x] Completion tombstone in `OAuthSessionAuthRequestStore`; authorize
      duplicate-resume ⇒ profile notice redirect, no second code, no grant
      error; approve allow replay ⇒ idempotent callback redirect;
      deny-after-complete ⇒ no-op.
- [x] `UserClientAuthorizationRepository::authorize` insert-ignore
      semantics (concurrent allow cannot 500 on the unique index).
- [x] `oauth_approve.twig` disable-on-submit (progressive enhancement).
- [x] Unit: tombstone window, replay branches, log+assert. Integ: exact
      double-submit sequence (allow, allow, authorize, authorize) yields one
      code and no error page; deny flow unchanged.
- [x] Gates as above. One commit.

### M3 branch log (2026-12-24, `stack/identity-registry-m3-approve-idempotent`)

- Stacked on M2 `e26efa4` per dispatcher task (design allows M3 to land
  first; stacking keeps one linear history). No migration, no deploy,
  no push; gamma deploy remains M8.
- Redis-session locking: `SessionStorage` sets the phpredis handler with
  `save_path` database/prefix only, and nothing in the repo sets
  `redis.session.locking_enabled`, which defaults to **0** in phpredis —
  concurrent same-session requests are **not** serialized. The tombstone
  design is correct without locking for sequential double-submit/retry/
  back-button replays; two truly concurrent authorize resumes that both
  loaded the stored request before either cleared it could still both
  finalize (pre-existing race, unchanged). Enabling session locking is
  a separate operational decision, not smuggled into M3.
- Tombstone: `oauth_completed` session key `{client_id, completed_at}`,
  10-minute window, marked in finalize before `clearAuthorizationState()`
  (which deliberately preserves it). Storing a new auth request clears
  it, so a later flow's deny/error cannot resurrect an earlier flow's
  notice. Malformed/future timestamps are not trusted.
- Authorize duplicate resume = no stored request + fresh tombstone + no
  OAuth params ⇒ 302 `/resources/profile?success=already_approved`
  (new profile banner), logged `oauth authorize duplicate replay`.
  Requests with OAuth params are a new flow and validate normally.
- Approve POST allow: double-allow before finalize re-runs insert-ignore
  `authorize()` and logs `replay=true`; allow with no stored request but
  tombstone/approved flag ⇒ idempotent 302 to the sanitized callback,
  approval flag consumed so it cannot leak consent into a later flow;
  allow with no flow at all never sets the approved flag (warning log,
  `outcome=no_auth_request`). Deny after completion ⇒ no-op profile
  notice, tombstone preserved; deny in a live flow unchanged. GET of the
  approve form after completion ⇒ profile notice instead of re-rendering
  consent for a delivered callback.
- Consent race: `authorize()` catches duplicate-key `PDOException`
  (SQLSTATE 23000 or `Duplicate` message, same pattern as
  `UsernameClaimRepository`) as insert-ignore no-op with a debug log;
  other PDO failures rethrow.
- `oauth_approve.twig` disables both buttons on submit via a deferred
  timeout so the clicked button's `action` value still rides along;
  progressive enhancement only.
- Gates (hal9k scratch + isolated integ container on :37083 against the
  integ DB/Redis; gamma app container untouched, no deploy/push):
  unit 1250 tests green (M2: 1233; +17), phpstan clean, psalm
  touched-files only pre-existing magic-method/property noise,
  Infection touched 439 mutants, mutation code coverage 100%, covered
  MSI 100% (thresholds 80/80 not lowered), integ approve file 11/11
  (new double-submit/allow-replay/deny-after-complete/disable-on-submit
  4/4), full integ 102 tests with the same 4 docker-CLI-in-runner
  isolation failures as M1/M2 (mailbox ×2, PVH, ProdDi).
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy is
      M8, not M3.

## M4 — Host registry + admin CRUD

- [x] Migration: `hosts` + `host_registry_meta` (serial singleton).
- [x] Host service: validation (domain/URL/enums), create/update/status
      transitions with reason, serial increment + audit on every mutation.
- [x] Routes/UI: `GET/POST /management/hosts`, `POST /management/hosts/{id}`
      (admin + CSRF, clients-table Twig pattern). Join policy labelled
      "declared by host — registry publishes, does not set".
- [x] Idempotent host seed script (upsert by domain; values supplied at run
      time, never hardcoded in migration).
- [x] Unit: validation + status/serial/audit branches. Integ: CRUD happy
      path, non-admin denied, serial monotonic across mutations.
- [x] Gates as above. One commit.

### M4 branch log (2026-12-24, `stack/identity-registry-m4-host-registry`)

- Stacked on M3 `5770160`. No deploy, no push; gamma deploy + operator
  seed values remain M8. Host rows are never hardcoded: `bin/seed-hosts.php`
  takes a JSON file (or stdin) of operator-confirmed entries and upserts
  by domain; the docblock shows the staging shape (Rhorho `pending`,
  SwordKnight `active`, `example.org` placeholders) for M8 to fill in.
- Domain and environment are immutable after create (a domain change is
  a new host; a staging host cannot be edited into the prod allowlist,
  invariant 5). Status transitions require `status_reason`; a reason-only
  edit without a transition is a no-op and the recorded reason is kept.
  No-op updates (the seed re-run case) bump neither serial nor audit.
- Every mutation increments the `host_registry_meta` serial (atomic
  `serial = serial + 1`; no AARO transaction API, same constraint as M1)
  and writes `registry_audit_log` (`host_created`/`host_updated` with
  changed fields + serial). Audit failure is logged, not fatal, matching
  the username registry. Every decision branch logs
  `host registry decision` and is asserted.
- Validation: domain shape (lowercase, no scheme/port, at least one dot),
  endpoint URLs http/https, Matrix server_name domain[:port], admin
  contact email shape, `client_ids` list/comma-string of
  `[A-Za-z0-9._-]` deduped, enum membership, 255-char caps. Join policy
  defaults `approval`, status defaults `pending`, environment is required
  (never defaulted to prod).
- Gates (hal9k scratch + isolated integ container on :37084 against the
  integ DB/Redis; gamma app container untouched, no deploy/push):
  unit 1293 tests green (M3: 1250; +43 host), phpstan clean, psalm
  touched-files only pre-existing `UserEntity::getUserId` magic-method
  noise, Infection touched 449 mutants, mutation code coverage 100%,
  covered MSI 96.21% (thresholds 80/80 not lowered; 17 escaped are
  repository plumbing — LIMIT/cast/match-arm mutants), integ new 2/2,
  full integ 104 tests with the same 4 docker-CLI-in-runner isolation
  failures as M1–M3 (mailbox ×2, PVH, ProdDi). Migration verified on the
  integ DB; seed script exercised twice against it (created serial 1→2,
  re-run `unchanged` at serial 2). Integ reseeder purges hosts and
  resets the serial singleton between tests.
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy is
      M8, not M4.

## M5 — Signed registry document

- [x] `GET /.well-known/amtgard-host-registry.json`: JWS compact via
      existing ES256 path (`OAuthKeyMaterial` + signer + `JwksFactory` kid),
      `typ=amtgard-host-registry+jwt`, `aud=amtgard-host-registry`,
      payload `{iss, aud, serial, iat, exp, hosts[]}` incl.
      active/suspended/removed, excl. pending; `Cache-Control: public,
      max-age=300`, `ETag`/304.
- [x] Consumer contract documented (allowlist derivation, environment
      filter, local subtraction sovereign) in design.md addendum or
      `docs/`; no unsigned variant.
- [x] Unit: document builder + JWS verify against test JWKS, typ/aud
      separation from id_token. Integ: fetch + verify signature/serial,
      ETag 304, suspended host present with status, pending absent.
- [x] Gates as above. One commit.

### M5 branch log (2026-12-24, `stack/identity-registry-m5-signed-registry`)

- Branch name per dispatcher task (`-signed-registry`), stacked on M4
  `365246d`; table above keeps the design-time name. No deploy, no
  push; gamma deploy remains M8.
- `HostRegistryDocument` signs through the existing path exactly as
  `AmtgardIdpJwt` does: `OAUTH_PRIVATE_KEY` via `OAuthKeyMaterial`,
  container-bound `Signer` algorithm (ES256 on gamma), RFC 7638 kid
  from `JwksFactory` over `OAUTH_PUBLIC_KEY`; header
  `typ=amtgard-host-registry+jwt` (firebase/php-jwt `head` merge),
  payload `aud=amtgard-host-registry`, `exp=iat+24h`. Host entries
  publish the §4.1 fields minus the internal `id`; pending excluded,
  suspended/removed included so allowlists drop them. Public
  controller (`application/jose`, no auth, no unsigned variant),
  `ETag: "<serial>"`, `If-None-Match` (exact/weak/list/`*`) → 304.
- `HostRegistryDocumentVerifier` is the reference consumer helper:
  typ/alg/kid-against-JWKS, signature (tamper ⇒ `signature_invalid`),
  aud/iss pinning, exp/iat/lifetime, serial non-negative + optional
  minimum-serial rollback rejection, host-entry shape (a pending
  entry rejects), stable reason codes on
  `HostRegistryDocumentInvalid`, fail-closed. `allowlistDomains()`
  implements §4.3 derivation (active + environment match − local
  blocks, sorted). Contract documented in
  `docs/host-registry-consumer.md`, including the ETag/exp caveat:
  ETag tracks serial only, so consumers refetch unconditionally
  once their cached copy nears `exp`. Every build/verify/allowlist/
  serve decision branch logs `host registry document decision` and
  is asserted.
- Gates (hal9k scratch + isolated integ container on :37085 against
  the integ DB/Redis; gamma app container untouched, no
  deploy/push): unit 1301 tests green (M4: 1293; +8 document),
  phpstan clean, psalm touched-files clean, Infection touched 205
  mutants, mutation code coverage 100%, covered MSI 100%
  (thresholds 80/80 not lowered), integ new 1/1 (fetch/verify vs
  published JWKS, serial/ETag 304, suspended+removed present,
  pending absent, tamper rejected), full integ 105 tests with the
  same 4 docker-CLI-in-runner isolation failures as M1–M4
  (mailbox ×2, PVH, ProdDi).
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy
      is M8, not M5.

## M6 — Primary-home preference

- [x] Migration: `users.primary_host_id` FK nullable `ON DELETE SET NULL`,
      `users.primary_home_visibility` enum default `private`.
- [x] Profile card: select active host / clear / visibility toggle with
      consent copy; POST route session + CSRF.
- [x] Claim `amtgard_primary_home` (domain) in id_token/userinfo only when
      public and host active; omitted otherwise. No rights/membership
      semantics anywhere.
- [x] Unit + integ: set/clear/visibility matrix, suspended host omits
      claim, private never emitted.
- [x] Gates as above. One commit.

### M6 branch log (2026-12-24, `stack/identity-registry-m6-primary-home`)

- Stacked on M5 `07280f8`. No deploy, no push; gamma deploy remains
  M8. Primary-home is routing/discovery only (invariant 4): the
  profile copy says it does not join the user to the host or grant
  rights, and nothing in the service, claim, or UI confers membership.
- `PrimaryHome` service over `users.primary_host_id` (unsigned to
  match `hosts.id` — a signed FK column is rejected by MySQL, caught
  on the integ DB) + `primary_home_visibility` (default `private`).
  Selecting a host requires it to exist and be `active`; keeping the
  already-selected host is always allowed, so a visibility toggle
  never forces a clear when the host was suspended/removed meanwhile
  (preference retained for reinstatement, claim omitted). No-op
  updates write nothing. Every decision branch logs
  `primary home decision` (audit) / `primary home claim decision`
  (app) and is asserted.
- Claim: `amtgard_primary_home` (host domain) in id_token and
  userinfo **only** when visibility is public and the host is active;
  private is stored-only and never emitted, suspended/removed omits.
  Like `preferred_username` it is not profile-scope-gated (design §5
  conditions emission on visibility alone); resolved fresh at token
  time in `IdentityRepository` / userinfo via
  `PrimaryHome::publicClaimDomain`, re-added past the ClaimExtractor
  in `OidcIdTokenResponse`, advertised in discovery
  `claims_supported`. No authorization-JWT claim, no confidential
  lookup endpoint (follow-up per design §10).
- Profile card lists active hosts only (a retained inactive selection
  shows as its own selected option with a kept-but-not-shared note),
  clear option, private/public visibility with consent copy
  ("Public reveals your primary host's domain… Private is never
  shared"). POST `/resources/profile/primary-home`, session + CSRF.
- Gates (hal9k scratch + isolated integ container on :37086 against
  the integ DB/Redis; gamma app container untouched, no
  deploy/push): unit 1339 tests green (M5: 1301; +38), phpstan
  clean, psalm touched-files only AARO magic-method noise
  (getUserId/setPrimaryHomeDomain, same class as neighbours), Infection touched 775 mutants, mutation code coverage
  100%, covered MSI ~97.7% (thresholds 80/80 not lowered), integ
  new 1/1 (77 assertions: private omitted, public claim in
  id_token/userinfo without profile scope, suspended selection
  rejected, suspension omits claim + retains preference, clear),
  full integ 106 tests with the same 4 docker-CLI-in-runner
  isolation failures as M1–M5 (mailbox ×2, PVH, ProdDi). Migration verified on the integ DB
  (FK `ON DELETE SET NULL`); integ reseeder resets preferences
  before purging hosts.
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy
      is M8, not M6.

## M7 — Synthetic account + headless gate

- [x] Seed script (design §7): fail-closed gating — explicit env flag +
      issuer allowlist + not-prod-issuer; synthetic user with reserved
      claim (`source='synthetic'`), password from env/vault only, no policy
      claims; dedicated `is_dev` client with `requires_username_claim`.
      Idempotent; password rotation by re-run.
- [x] Gate script: authorize → (claim gate first run) → approve → token →
      userinfo against a base URL; asserts code/state, `preferred_username`,
      id_token signature via JWKS, registry document verifies. Runnable
      against integ stack and gamma.
- [x] Unit: seed gating refusals (prod issuer, missing flag) log+assert.
      Integ: seed + gate script green on integ stack.
- [x] Gates as above. One commit. **No test-login endpoint** (decision,
      design §7).

### M7 branch log (2026-12-24, `stack/identity-registry-m7-synthetic-gate`)

- Stacked on M6 `2085a02`. No deploy, no push; gamma seed/gate run is
  M8. Operator runbook: `docs/synthetic-gate.md`.
- Seed (`bin/seed-synthetic.php` + `SyntheticAccountSeeder`): refuses
  before container bootstrap unless `IDP_SYNTHETIC_SEED=1` and the
  `APP_URL` host is allowlisted (`idp-dev.amtgard.com` https-only,
  `localhost`/`127.0.0.1`) and not the prod issuer; the seeder
  re-checks with logging. `ENVIRONMENT` is deliberately not consulted
  (gamma may run the prod image). Converges user
  `synthetic@example.invalid` (local password from env/vault only),
  claim `synthetic-gate` via new `UsernameRegistry::claimSynthetic`
  (`source='synthetic'`), and confidential `is_dev` client
  `synthetic_gate` with `requires_username_claim`, no IAM service.
  Refuses if the user holds policy claims or the name is owned by
  another subject; client secret must be alphanumeric-only (design
  §1); email must stay `@example.invalid`. Re-run rotates
  password/secret, unchanged is a no-op. The claim is seeded up
  front, so a normal gate run reports `claim_gate: not_encountered`;
  the gate still walks the claim page if it ever encounters it.
- Gate (`bin/synthetic-gate.php` + `SyntheticGateRunner`): same host
  allowlist for the target (never prod), base URL canonicalized to
  the validated issuer origin, interstitial URLs constructed on that
  origin (server Locations matched by path only, never followed).
  Asserts discovery issuer, JWKS, signed registry document via the
  M5 verifier, local login, authorize claim/approve interstitials,
  code+state, token, id_token signature via JWKS (`iss`/`aud`/
  `nonce`/`preferred_username`), userinfo. Secrets/codes/tokens are
  never printed or logged; every decision branch logs and is
  asserted. Integ reseeder purges the synthetic user/client between
  tests.
- Gates (hal9k scratch + isolated integ container on :37087 against
  the integ DB/Redis, FPM pool `ENVIRONMENT=DEV_INTEG`; gamma app
  container untouched, no deploy/push): unit 1366 tests green
  (M6: 1339; +27), phpstan clean, psalm touched-files only AARO
  magic-method/property noise in the seed store (same class as
  neighbours; Synthetic services clean incl. taint), Infection
  touched 777 mutants, mutation code coverage 100%, covered MSI
  98% (thresholds 80/80 not lowered; escaped are store plumbing
  casts/persist-removal), integ new 1/1 (55 assertions: refusals,
  seed shape, gate, consented re-run, simulated first-run claim
  gate, rotation, prod-target refusal), full integ 107 tests with
  the same 4 docker-CLI-in-runner isolation failures as M1–M6
  (mailbox ×2, PVH, ProdDi).
- [ ] Dispatcher independently re-runs gates; FF merge. Gamma deploy
      + synthetic seed/gate against idp-dev is M8, not M7.

## M8 — Gamma deploy + verification (idp-dev only)

- [ ] Preconditions: M1–M7 FF-merged to main; confirm target host/issuer is
      gamma idp-dev, **not** prod; DB backup taken.
- [ ] `gb deploy` on gamma (Phinx in inactive slot); health green.
- [ ] Run username audit; seed staging hosts (operator-confirmed values);
      seed synthetic account; set `requires_username_claim` on gamma Rhorho
      Flarum + MAS clients (secrets alphanumeric-only if rotated).
- [ ] Verify: discovery/JWKS unchanged; registry document verifies against
      JWKS (serial, staging hosts, environment labels); synthetic gate
      script green against gamma; approve double-submit manually or via
      gate script; Noah staging login claims canonical name and Rhorho
      provisions it verbatim (`preferred_username` in id_token/userinfo).
- [ ] Rollback readiness: `gb revert` path confirmed; migrate-down only
      with backup + explicit say-so (design §9).
- [ ] Record results + any follow-ups (orkuser consumer audit, kingdom
      reserved names, registry governance) in branch log. Prod remains
      untouched and separately gated.
