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

- [ ] Read-only audit script for existing `users.username` (non-empty,
      case-insensitive duplicates, invalid per design §3.2, reserved
      collisions); run on gamma, record output in branch log.
- [ ] Verify AARO `Database` transaction support; record decision
      (transaction vs compensating action, design §3.1).
- [ ] Migration: `username_claims` + `registry_audit_log`; reserved-name
      seed (design §3.2); legacy backfill rule (valid+unique+non-reserved ⇒
      `claimed`/`legacy`, else unclaimed + reported, never suffixed).
- [ ] `UsernameRegistry` service: normalize/validate, availability
      (collapsed `unavailable` reason), claim (race-safe insert, mirror to
      `users.username`, audit), admin rename (tombstone + claim + mirror,
      reason required), reserve/release.
- [ ] Routes: `GET /resources/profile/username`,
      `GET …/username/availability` (session auth + throttle),
      `POST …/username` (CSRF); profile card in `profile.twig`.
- [ ] Management: `GET /management/usernames` (search/list),
      `POST /management/usernames/{username}/rename`, reserve/release —
      admin + CSRF.
- [ ] Claims: `preferred_username` whenever claimed (id_token + userinfo,
      not profile-gated); add to authorization JWT `baseClaims`; `orkuser`
      documented deprecated-alias (design §3.5).
- [ ] Unit: validation matrix, claim races/conflicts, rename/tombstone,
      reserved, scoped-claims change, decision-branch log+assert.
      Integ: claim flow, availability, userinfo/id_token claim, profile UI,
      non-admin denied on management routes, reseeder purges registry rows.
- [ ] Gates: test + Infection touched + integ + stan. One commit.

## M2 — Authorize gate (claim before provisioning)

- [ ] Migration: `clients.requires_username_claim` boolean default false;
      admin client form checkbox (pattern: `is_dev`).
- [ ] `OAuthAuthorizeAction`: authenticated + client requires claim + user
      unclaimed ⇒ redirect to claim page, resume `/oauth/authorize` after
      claim with session auth request intact. Claimed users and unflagged
      clients unaffected.
- [ ] Unit + integ: gated client blocks unclaimed, claim resumes to
      approve/finalize with code+state; ungated client unchanged;
      `prompt=none` + unclaimed + gated ⇒ error redirect, no HTML
      interstitial (decide error code in branch log, assert it).
- [ ] Gates as above. One commit.

## M3 — Approve idempotency (independent of M1/M2)

- [ ] Verify Redis-session locking behaviour; record in branch log.
- [ ] Completion tombstone in `OAuthSessionAuthRequestStore`; authorize
      duplicate-resume ⇒ profile notice redirect, no second code, no grant
      error; approve allow replay ⇒ idempotent callback redirect;
      deny-after-complete ⇒ no-op.
- [ ] `UserClientAuthorizationRepository::authorize` insert-ignore
      semantics (concurrent allow cannot 500 on the unique index).
- [ ] `oauth_approve.twig` disable-on-submit (progressive enhancement).
- [ ] Unit: tombstone window, replay branches, log+assert. Integ: exact
      double-submit sequence (allow, allow, authorize, authorize) yields one
      code and no error page; deny flow unchanged.
- [ ] Gates as above. One commit.

## M4 — Host registry + admin CRUD

- [ ] Migration: `hosts` + `host_registry_meta` (serial singleton).
- [ ] Host service: validation (domain/URL/enums), create/update/status
      transitions with reason, serial increment + audit on every mutation.
- [ ] Routes/UI: `GET/POST /management/hosts`, `POST /management/hosts/{id}`
      (admin + CSRF, clients-table Twig pattern). Join policy labelled
      "declared by host — registry publishes, does not set".
- [ ] Idempotent host seed script (upsert by domain; values supplied at run
      time, never hardcoded in migration).
- [ ] Unit: validation + status/serial/audit branches. Integ: CRUD happy
      path, non-admin denied, serial monotonic across mutations.
- [ ] Gates as above. One commit.

## M5 — Signed registry document

- [ ] `GET /.well-known/amtgard-host-registry.json`: JWS compact via
      existing ES256 path (`OAuthKeyMaterial` + signer + `JwksFactory` kid),
      `typ=amtgard-host-registry+jwt`, `aud=amtgard-host-registry`,
      payload `{iss, aud, serial, iat, exp, hosts[]}` incl.
      active/suspended/removed, excl. pending; `Cache-Control: public,
      max-age=300`, `ETag`/304.
- [ ] Consumer contract documented (allowlist derivation, environment
      filter, local subtraction sovereign) in design.md addendum or
      `docs/`; no unsigned variant.
- [ ] Unit: document builder + JWS verify against test JWKS, typ/aud
      separation from id_token. Integ: fetch + verify signature/serial,
      ETag 304, suspended host present with status, pending absent.
- [ ] Gates as above. One commit.

## M6 — Primary-home preference

- [ ] Migration: `users.primary_host_id` FK nullable `ON DELETE SET NULL`,
      `users.primary_home_visibility` enum default `private`.
- [ ] Profile card: select active host / clear / visibility toggle with
      consent copy; POST route session + CSRF.
- [ ] Claim `amtgard_primary_home` (domain) in id_token/userinfo only when
      public and host active; omitted otherwise. No rights/membership
      semantics anywhere.
- [ ] Unit + integ: set/clear/visibility matrix, suspended host omits
      claim, private never emitted.
- [ ] Gates as above. One commit.

## M7 — Synthetic account + headless gate

- [ ] Seed script (design §7): fail-closed gating — explicit env flag +
      issuer allowlist + not-prod-issuer; synthetic user with reserved
      claim (`source='synthetic'`), password from env/vault only, no policy
      claims; dedicated `is_dev` client with `requires_username_claim`.
      Idempotent; password rotation by re-run.
- [ ] Gate script: authorize → (claim gate first run) → approve → token →
      userinfo against a base URL; asserts code/state, `preferred_username`,
      id_token signature via JWKS, registry document verifies. Runnable
      against integ stack and gamma.
- [ ] Unit: seed gating refusals (prod issuer, missing flag) log+assert.
      Integ: seed + gate script green on integ stack.
- [ ] Gates as above. One commit. **No test-login endpoint** (decision,
      design §7).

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
