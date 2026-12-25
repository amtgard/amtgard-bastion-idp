# Design — Identity registry (username + host) for the Amtgard IDP

**Companion:** [milestones.md](./milestones.md) (M0 is this design; M1+ implement)
**Upstream:** Rhorho `docs/m0/07-dms-scale-multisystem-2026-12-23.md` §5–§8
(main `45c16d1`): IDP coordinates identities; canonical username claimed before
Matrix provisioning; host registry is a signed directory/federation allowlist,
never authorization; primary-home is routing only; IDP work precedes onboarding.
**Authorization:** Noah, 2026-12-23 — propose + implement + deploy **gamma
(idp-dev) only, never prod**. Nothing in this stack touches prod or CrowdSec.

## 1. Current state (inspected on `main` @ `96fef2f`)

- `users.username` exists (`UserEntity::$username`, migration
  `20251009133831_add_ork_user_metadata`, `varchar(255)`, **no unique index**)
  but **nothing in `src/` writes it**: registration and every social-login
  creator (`UserRepository::configureNewUser`) leave it unset. It is a dead
  column today, which makes it safe to adopt as the canonical-handle mirror
  after a data audit (§3.4).
- `preferred_username` is already wired end to end, conditionally:
  `OidcClaimFactory::fromUser` emits it from `users.username` when non-empty;
  `OAuthUser::getClaims` feeds the id_token; `OidcUserInfoController` returns
  it only under the `profile` scope; discovery already advertises it in
  `claims_supported`. Today it is therefore almost always **absent**, which is
  why Rhorho derives a handle from `name` — the fallback §5 of the Rhorho doc
  exists to kill.
- Trap: the authorization JWT's `orkuser` claim is also `$user->username`
  (`AuthorizationJwtAssembler::baseClaims`), i.e. the same dead column, *not*
  `user_ork_profiles.username`. Populating `users.username` silently changes
  `orkuser` semantics for every consumer of `/resources/jwt`. §3.5 handles this.
- Profile UI is `templates/profile.twig` + `ResourcesController::profile`
  (session auth via `LocalIdpAuthMiddleware`, CSRF via `CsrfMiddleware` on
  POSTs, error/success query-param banners). There is no username UI.
- Admin/management is `/management/clients` (`ManagementController`,
  `templates/management/clients.twig`) gated by `LocalAdminUserMiddleware` →
  `UserAuthority::isAdmin` (ORK IAM policy `Idp:0::::IDP/EditClient`, fail
  closed). Clients (`clients` table, `Client` entity) already carry an
  `is_dev` flag with admin-UI checkbox — the pattern a
  `requires_username_claim` flag would follow. Client secrets must stay
  alphanumeric-only (League does not urldecode Basic credentials; Rhorho
  §7.2) — relevant when registering gamma clients, not changed here.
- Migrations are Phinx (`db/migrations/`, MySQL/MariaDB, `change()` style,
  timestamped). Recent tables (`ork_claim_pending`) use string UUID PKs and
  explicit indexes. No `db/seeds` content is in use; integ fixtures seed via
  `tests/Integration/seed.php`.
- Signing: ES256 is live. `AmtgardIdpJwt` signs with `firebase/php-jwt`
  `JWT::encode($claims, $privateKey, $signer->algorithmId(), $kid)` where the
  key comes from `OAuthKeyMaterial::readFromEnv('OAUTH_PRIVATE_KEY')` and
  `kid` is the RFC 7638 thumbprint from `JwksFactory` over
  `OAUTH_PUBLIC_KEY`; `/.well-known/jwks.json` publishes current (+previous
  during overlap) keys, and discovery derives
  `id_token_signing_alg_values_supported` from the JWKS. **A signed registry
  document can reuse exactly this path** (§4.3) — no new key infrastructure.
- Approve flow: `GET /oauth/authorize` stores the League `AuthorizationRequest`
  serialized in the session (`OAuthSessionAuthRequestStore`), redirects to
  `GET /oauth/approve`; `POST /oauth/approve` (`OAuthApproveAction`, CSRF)
  `markApproved()`, records permanent consent via
  `UserClientAuthorizationRepository::authorize` (check-then-insert against a
  unique `(user_identifier, client_id)` index), 302s to `callback`
  (`/oauth/authorize`); the resumed authorize finalizes (mints the code) and
  `clearAuthorizationState()`. Double-submit failure modes are in §6.
- Tests: `composer test` = PHPUnit unit (sqlite, excludes Integration/Live);
  `composer integ` = HTTP integ against the dev stack on `:37080`
  (`scripts/integ.sh` up/down, `IntegTestCase` reseeds fixtures per test,
  `IntegFixtures` + `seed.php` create a local-password player + admin and
  confidential clients). Local password login already exists
  (`AuthController::login`, `RegistrationService`); gamma being
  "social-login-only" is deployment state (no local users seeded), not code.
  `ENVIRONMENT` is `DEV`/`DEV_INTEG`/`PROD` from compose/Dockerfile
  (`idp_is_prod_environment()`); **gamma may run the prod image**, so
  `ENVIRONMENT != PROD` alone must never gate a dangerous feature (§7).
- Deploy: generic-green-blue (`gb deploy` pulls `main`, builds inactive slot,
  runs composer + Phinx in-container, health-checks, switches nginx, keeps
  previous slot; `gb revert` rolls back). See README "Production" and
  `docs/deploy-gb-host-env-vault.md`.

## 2. Invariants (from Rhorho §5–§8, non-negotiable)

1. One canonical username per IDP subject, globally unique, claimed **before**
   first Matrix/Flarum provisioning anywhere; provisioned verbatim as Flarum
   username and Matrix localpart. Display name stays per-system editable.
2. No self-service rename. Admin rename only, as an exception (§3.3).
3. Registry ≠ authorization. Neither registry grants anything inside a host:
   join policy (open/approval/invite-only), groups, admin are local-grant
   only; the IDP owner cannot elevate themselves on a host they do not
   operate; no role/policy claim is ever trusted for local rights.
4. Primary-home is an optional routing/discovery preference. It moves and
   merges nothing, confers no membership.
5. Staging hosts never enter the prod federation allowlist; environments are
   labelled in the registry document and consumers filter on them.
6. This stack deploys to gamma (idp-dev) only. Prod rollout is a separate,
   later decision with its own audit (§3.4) and consumer check (§3.5).

## 3. Username registry (v1 item 1)

### 3.1 Data model

New table `username_claims` — the registry of record:

| Column | Type | Notes |
|---|---|---|
| `username` | `varchar(30)` PK | normalized (lowercase) canonical name |
| `user_id` | `varchar(36)` NULL, **unique** | IDP subject UUID (`users.user_id`); NULL for reserved/tombstoned. MySQL unique allows many NULLs, so one claimed name per user is enforced by the index |
| `former_user_id` | `varchar(36)` NULL | set on tombstone (admin rename / account deletion); non-unique so the user can claim a new name |
| `status` | `enum('claimed','reserved','tombstoned')` | |
| `source` | `varchar(32)` | `self`, `admin`, `legacy`, `seed`, `synthetic` |
| `claimed_at`, `updated_at` | `datetime` | |
| `note` | `varchar(255)` NULL | admin reason (required for rename/reserve) |

`users.username` becomes a **denormalized mirror** of the claimed name,
written in the same operation, so `OidcClaimFactory` and the authorization
JWT keep working with no join and no signature changes. The registry table is
authoritative; a reconciliation check (audit query in M1, §3.4) must show zero
mirror/registry divergence. A unique index on `users.username` is added only
in a follow-up migration after the legacy audit is clean (§3.4) — the PK on
`username_claims.username` already enforces global uniqueness from day one,
including against reserved and tombstoned names.

Shared audit table `registry_audit_log` (`id` UUID PK, `actor_user_id`,
`action`, `subject` e.g. username/domain, `details` JSON, `created_at`) used
by username and host registry mutations alike. Registry changes are
operator-visible (Rhorho §6.6 mitigation).

Atomicity: no transaction helper is evident in the AARO repositories today
(raw `Database::execute` is the pattern, e.g. `OrkClaimPendingRepository`).
M1 first checks the AARO `Database` API for transaction support; if absent,
claim = insert registry row first (PK conflict ⇒ taken, the race-safe step),
then update the mirror, with a compensating registry delete + audit entry if
the mirror write fails. Decision recorded in the M1 branch log either way.

### 3.2 Validation and reserved names

- Normalize: trim, lowercase. Then `^[a-z0-9][a-z0-9_-]{1,28}[a-z0-9]$`
  (3–30 chars from `[a-z0-9_-]`, no leading/trailing `-`/`_`). This is a
  subset of Matrix localpart and Flarum username charsets, so the name
  provisions verbatim on both. No dots (avoids MXID/mention parsing edges),
  no consecutive-separator ban in v1 (harmless; revisit if abused).
- Reserved names are `status='reserved'` rows, seeded by migration:
  `admin, administrator, moderator, mod, system, root, support, help,
  amtgard, idp, ork, rhorho, swordknight, matrix, synapse, element, flarum,
  federation, registry, official, staff, owner, security, abuse, postmaster,
  webmaster, noreply, no-reply, everyone, here, channel, room`. Kingdom and
  staff-title names (Rhorho §5) are **not invented in code**: admins add them
  as reserved rows via the management UI (§4.2 pattern) before onboarding;
  the seed list above is the floor. Reserved rows can be released only by an
  admin action with a note, audit-logged.
- Availability/claim responses collapse claimed/reserved/tombstoned into one
  `unavailable` reason for non-admins — no owner, status, or existence
  oracle beyond "you can't have it". Admins see the real status.

### 3.3 Claim UX, routes, rename

IDP-hosted claim (Rhorho §5 open decision — resolved here in favour of
IDP-hosted, because the claim must precede provisioning on *any* host and the
IDP page works before any host exists; per-system wizards deep-link to it):

- `GET /resources/profile/identity` — canonical identity page (session
  auth; Noah 2026-12-25): secondary page behind a button/link at the
  bottom of the profile page, holding both the canonical username
  claim/display and the primary-home preference. This is the
  URL-addressable integration target — deep-link with
  `?return=<sanitized internal target>` to resume after a claim;
  unauthenticated deep links bounce through login and return here.
  Legacy `GET /resources/profile/username` 302-redirects here
  preserving query. Shows the current claimed name if any (read-only,
  with "this is your permanent handle" copy), else the claim form with
  live availability check.
- `GET /resources/profile/username/availability?username=…` — session auth,
  JSON `{available: bool, reason: ok|invalid|unavailable}`. Authenticated
  only + per-session throttle (simple session counter in v1; the only rate
  limiter today is log-reader-specific) to blunt scraping. Handles are
  public by design, so this is abuse control, not secrecy.
- `POST /resources/profile/username` — CSRF + session auth. Validates,
  inserts claim, mirrors to `users.username`, audit-logs, redirects to
  the identity page with success banner (or the sanitized return target). Already-claimed users get a no-op redirect
  (idempotent re-submit of the same name; a *different* name is rejected —
  no self rename, ever, in v1).
- Profile page carries only a bottom "Canonical Username & Primary Home"
  button linking to the identity page (Noah 2026-12-25); neither block
  renders on the main profile.
- **Authorize gate:** new `clients.requires_username_claim` boolean
  (default false, admin-UI checkbox like `is_dev`). In
  `OAuthAuthorizeAction`, after authentication and before consent/finalize:
  if the client requires a claim and the user has none, redirect to the
  claim page with a return to `/oauth/authorize`; the serialized auth
  request stays in session, so claiming resumes the flow exactly where it
  left off. Gamma Rhorho Flarum + MAS clients get the flag set; every other
  client (SKBC etc.) is unaffected. This is the mechanical guarantee that
  claim precedes provisioning.
- **Admin rename** (`POST /management/usernames/{username}/rename`, admin +
  CSRF, reason required): tombstones the old name (`status='tombstoned'`,
  `user_id`→`former_user_id`), claims the new name for the same user,
  updates the mirror, audit-logs both. The old name can never be re-claimed
  by anyone (history attribution). Copy warns that Matrix localparts do not
  follow — rename after provisioning means divergent MXIDs (Rhorho §5b).
  Admin reserve/release and a searchable claims list live on the same
  management page. Account deletion (existing manual process) must tombstone
  the name; noted in the runbook, automated when deletion is.

### 3.4 Existing-data audit and backfill

Before the M1 migration runs anywhere real, a read-only audit (script in M1,
run on gamma; prod read-only later, separately authorized) reports over
`users.username`: non-empty count, case-insensitive duplicates, names failing
§3.2 validation, reserved-list collisions. Expected on gamma: ~zero
non-empty (nothing writes the column). Backfill rule in the migration:
valid + unique + non-reserved legacy names become `claimed` rows
(`source='legacy'`); anything else is left unclaimed, mirror cleared only
with an audit entry, and listed in the migration output for admin
arbitration — never silently suffixed (Rhorho §5). The `users.username`
unique-index migration is a separate later milestone gated on a clean audit.

### 3.5 Claims contract change

- `preferred_username`: emitted **whenever a name is claimed**, in both
  id_token and `/oauth/userinfo`, no longer gated on the `profile` scope
  (`OidcUserInfoController::scopedClaims` treats it like `sub`; `name` /
  `updated_at` stay profile-gated). Rationale: the canonical handle is
  identity, not profile decoration, and a client that forgets `profile`
  must not fall back to deriving a handle from `name`. Unclaimed users omit
  the claim exactly as today — no breaking change for existing clients.
  Discovery `claims_supported` already lists it; no discovery change.
- Authorization JWT: add `preferred_username` to `baseClaims` alongside the
  existing claims. `orkuser` is **left as-is in v1** (it will start carrying
  the canonical handle because it reads the same column) and explicitly
  documented as deprecated-alias; repointing `orkuser` at
  `user_ork_profiles.username` is a follow-up gated on a consumer audit
  before any prod deploy. Claim-set change ⇒ PVH hash changes ⇒ cached
  authorization JWTs refresh through the existing PVH path; M1 integ covers
  `/resources/jwt` + validate after a claim.
- No `email_verified`, no role/policy claims added. Email is never a
  linking key (Rhorho §7.2).

## 4. Host registry (v1 item 2)

### 4.1 Data model

New table `hosts`:

| Column | Notes |
|---|---|
| `id` int PK | |
| `domain` `varchar(255)` unique | canonical domain, normalized lowercase, no scheme/port |
| `display_name`, `community` | e.g. kingdom/event/national, free text |
| `environment` `enum('prod','staging')` | staging never in prod allowlists |
| `status` `enum('pending','active','suspended','removed')` + `status_reason`, `status_changed_at` | drives federation admission only |
| `join_policy` `enum('open','approval','invite_only')` | **declared for display; set by the host, published by the registry** |
| `flarum_url`, `matrix_server_name`, `matrix_homeserver_url`, `mas_issuer`, `element_url` | endpoints, nullable |
| `admin_contact` | role address for federation incidents |
| `client_ids` JSON | IDP client IDs registered for this host (Flarum + MAS) |
| `signing_key_fingerprint` | host federation key fingerprint, nullable in v1 |
| `created_at`, `updated_at` | |

Plus singleton `host_registry_meta` (`id=1`, `serial` bigint, `updated_at`):
every host mutation increments `serial` in the same operation, so the
published document is monotonic and consumers can detect rollback/replay.
All mutations write `registry_audit_log` (§3.1).

Explicitly out of v1 (follow-ups, per Rhorho §6.3/§7.3): host-operator
countersignatures and domain-proof (DNS TXT / well-known) — v1 admission is
admin-CRUD only, i.e. the registry operator vouches; searchable directory UI;
allowlist generation tooling on hosts (the signed document is the gate, host
tooling consumes it). None of these block gamma.

### 4.2 Admin CRUD

`/management/hosts` (list + create form), `POST /management/hosts`,
`POST /management/hosts/{id}` (update incl. status transitions with reason)
— same `LocalAdminUserMiddleware` + CSRF pattern and Twig table style as
`/management/clients`. Validation: domain shape, URL shape for endpoint
fields, enum membership; decision branches logged + asserted per house rule.
Seed staging hosts on gamma via an idempotent seed script (upsert by domain)
run at deploy time with operator-confirmed values (Rhorho staging first);
domains/endpoints are **not** hardcoded in a migration.

### 4.3 Signed registry document

`GET /.well-known/amtgard-host-registry.json` — public, no auth (it is a
directory; admin contacts are role addresses). Body is a **JWS compact**
(`Content-Type: application/jose`) signed through the existing path:
`JWT::encode($payload, OAuthKeyMaterial::readFromEnv('OAUTH_PRIVATE_KEY'),
$signer->algorithmId(), $kid)` with `kid` from `JwksFactory`, exactly as
`AmtgardIdpJwt` does — feasible today, no follow-up needed. On gamma the
signer is ES256; consumers verify against `/.well-known/jwks.json` and must
accept the alg the JWKS advertises (overlap-safe).

Payload: `{iss, aud: "amtgard-host-registry", serial, iat, exp (iat+24h),
hosts: [...]}` where hosts includes `active`, `suspended`, and `removed`
entries (so allowlist generators *drop* suspended/removed domains on next
pull) and excludes `pending`. Header carries `typ:
"amtgard-host-registry+jwt"` plus the distinct `aud`, so the document can
never be replayed as an id_token or authorization JWT and vice versa.
`Cache-Control: public, max-age=300`, `ETag: "<serial>"` with
`If-None-Match` → 304. No unsigned JSON variant: an unsigned copy invites
consumers to skip verification; docs show the one-line decode for humans.

Key-reuse note: signing the registry with the IDP token key means one key
compromise hits both — but that key already mints identities for every host
(Rhorho §6.6), so v1 reuse adds no new blast radius and buys JWKS
verifiability. A dedicated registry key (published in the same JWKS with
`use=sig` + distinct kid, or a separate JWKS) is a recorded follow-up if
governance wants separation. Key rotation is announced by the JWKS itself;
hosts pin issuer + JWKS and fail closed outside published rotation.

Consumer contract (documented in M4, implemented host-side later):
`federation_domain_whitelist` := domains of `active` entries matching the
consumer's environment, minus local blocks. Local subtraction is sovereign;
local addition confers no registry standing.

## 5. Primary-home preference (v1 item 3)

`users.primary_host_id` (nullable FK → `hosts.id`, `ON DELETE SET NULL`) +
`users.primary_home_visibility` `enum('private','public')` default
`private`. Profile card: select among `active` hosts (environment matching
the deployment is the operator's seed concern on gamma), clear option,
visibility toggle with copy that public reveals where you're reachable.
Emitted as `amtgard_primary_home` (host domain) in id_token/userinfo **only
when visibility is public**; private is stored-only in v1 (a confidential-
client lookup endpoint is a follow-up if routing needs it). Changing it is a
preference edit: no provisioning, no membership, no rights (Rhorho §8.1).
Suspended/removed primary host: claim omitted, preference retained for
reinstatement.

## 6. Approve idempotency (v1 item 4)

Failure modes today on double-submit of Allow (double-click, retry, back
button): (a) both POSTs 302 to `/oauth/authorize`; the first finalizes and
clears session state, the second hits `validateAuthorizationRequest` with no
OAuth params and renders a misleading grant/invalid-request error — the
callback *was* delivered, but the user sees failure; (b) concurrent
`authorize()` check-then-insert races the unique index and can 500;
(c) Deny-after-Allow clears state the first flow still needs.

Fix, server-side first (JS is garnish):

1. `OAuthSessionAuthRequestStore` gains a completion tombstone:
   `markCompleted(clientId)` / `completedRecently()` (10-minute window,
   session-scoped).
2. `OAuthAuthorizeAction`: no stored request + fresh tombstone + request
   carries no OAuth params ⇒ 302 to `/resources/profile` with an
   "already approved" notice, never an error page. Requests *with* params
   are a new flow and validate normally. Finalize marks the tombstone
   before clearing authorization state. No second code is ever minted for
   the duplicate — the client already has the first.
3. `OAuthApproveAction` POST allow with no stored request but a tombstone
   (or already-approved flag) ⇒ idempotent 302 to the sanitized callback.
   Deny after completion ⇒ no-op redirect to profile; deny in a live flow
   behaves as today.
4. `UserClientAuthorizationRepository::authorize` becomes insert-ignore
   semantics (catch duplicate-key `PDOException` / `ON DUPLICATE KEY`
   no-op) so concurrent allows cannot 500.
5. `oauth_approve.twig`: disable both buttons on submit (progressive
   enhancement only; correctness never depends on it).

Session-locking note: whether Redis-backed PHP sessions serialize concurrent
same-session requests must be verified in M2, but the tombstone design is
correct with or without locking. Integ test drives the exact double-submit
sequence over HTTP (§8).

## 7. Synthetic test login (decision)

**Decision: no test-login endpoint, no new auth code path.** Local password
login already exists; gamma lacks only a seeded local user. M6 adds an
idempotent CLI seed script for a synthetic account (reserved-name claim
`source='synthetic'`, `example.invalid` email) plus a dedicated `is_dev`
client with `requires_username_claim` set, and a headless gate script that
drives authorize → claim-gate (first run) → approve → token → userinfo
against gamma and asserts `preferred_username` + signature via JWKS.

Gating, all required, fail closed: explicit env flag
(`IDP_SYNTHETIC_SEED=1`) **and** issuer (`APP_URL` host) on an allowlist
(`idp-dev.amtgard.com`, localhost) **and** not the prod issuer — because
gamma may run the prod image (`ENVIRONMENT=PROD`), environment alone proves
nothing. Password comes from vault/env at seed time, never committed;
rotation = re-run seed with a new password; the account holds no policy
claims and no admin. This satisfies Rhorho §7.2 "Noah is not the integration
test" without shipping a backdoor-shaped endpoint to prod code.

## 8. Test and gate plan (every milestone)

House rules: stacked branch `stack/identity-registry-m<N>-<slug>`, one commit
per milestone, FF-only to main, dispatcher independently re-runs gates.
Coverage thresholds 95/80 are not lowered (mainline ~92.6); new code fully
covered; every decision branch logs and is asserted.

- `composer test` (unit) — validators, claim service, registry document
  builder/signer (verify JWS against a test JWKS), scoped-claims change,
  approve tombstone logic, host validation. Decision-branch log+assert
  throughout.
- Infection on touched files (`scripts/mutation-test.sh` thresholds
  min-msi 80 / min-covered-msi 80, not lowered).
- `composer integ` for every HTTP-visible milestone: claim flow + availability
  + authorize gate + userinfo/id_token `preferred_username`; host CRUD
  authz (non-admin denied) + signed document fetch/verify/ETag; primary-home
  visibility; approve double-submit sequence; synthetic seed against the
  integ stack. Integ fixtures gain claimed/unclaimed users and a seeded host;
  reseeder purges registry rows like it purges authorizations today.
- `composer stan` (phpstan) clean on touched code; psalm per existing script
  if the milestone touches analysed surface.
- M0 (this design): docs gate only — no code, `git diff --check`, links
  resolve.

## 9. Migration, rollback, gamma deploy

- Migrations are additive (new tables, new nullable/defaulted columns:
  `clients.requires_username_claim`, `users.primary_host_id`,
  `users.primary_home_visibility`). Old code ignores them, so `gb revert`
  (previous slot) is a safe code rollback at any point; Phinx `down()` drops
  the new tables/columns and is **data-destructive** (claims/hosts lost) —
  rollback procedure is revert-code-first, migrate-down only with a backup
  and explicit say-so. Reserved-name seed lives in the M1 migration;
  host seeds are a deploy-time script (§4.2), never migration data.
- Gamma deploy (M7, after FF merge to main): confirm target host + issuer is
  idp-dev (never `idp.amtgard.com`), DB backup, `gb deploy` (Phinx runs in
  the inactive slot), run username audit (§3.4) + host seed + synthetic
  seed, set `requires_username_claim` on the gamma Rhorho clients, then
  verify: discovery/JWKS unchanged, registry document verifies against JWKS
  with expected serial/hosts, synthetic gate script green, real staging
  login (Noah) claims a name and Rhorho Flarum/MAS provision it verbatim as
  `preferred_username`. Rollback = `gb revert`; claims made meanwhile
  persist harmlessly (mirror column is read by old code as
  `preferred_username`/`orkuser`, which is benign-to-correct).

## 10. Risks and open decisions

- **`orkuser` semantics** (§3.5): v1 documents it as deprecated alias of the
  canonical handle; consumer audit + repoint to ORK profile username is a
  pre-prod follow-up. Risk if skipped: a consumer treating `orkuser` as the
  ORK login name breaks when names diverge.
- **Claim squatting / legacy arbitration**: first-come with proof of control
  (same subject already using the name in a linked system wins); contested
  names are admin arbitration, no silent suffixing. Claim-window length and
  arbitration owner are governance decisions for Noah before onboarding —
  the mechanism (reserve/tombstone/admin rename) supports any answer.
- **Kingdom/staff reserved names**: seed list is a floor; the full list is
  an admin task before onboarding (§3.2).
- **Registry governance**: v1 admission is IDP-admin CRUD. Multi-system
  governance, domain proof, host countersignatures are follow-ups (§4.1).
- **Dedicated registry signing key**: deferred (§4.3); revisit if registry
  trust must survive an IDP token-key compromise independently.
- **Primary-home private visibility**: stored-only in v1; if hosts need
  private routing lookups, add a confidential-client endpoint rather than
  widening the claim.
- **Availability endpoint abuse**: authenticated + throttled; if scraping
  appears, tighten throttle before considering response changes (handles
  are public by design).
- **AARO transaction support** unknown (§3.1): M1 verifies; compensating-
  action fallback is designed either way.
