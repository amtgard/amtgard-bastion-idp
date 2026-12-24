# Synthetic account + headless gate — operator runbook

Identity registry design §7 (`agent/cursor/identity-registry/design.md`).
There is **no test-login endpoint**: the synthetic account is an ordinary
local-password user seeded by CLI, and the gate logs in through the real
login form. It exists so integration checks never need a human login.

## Seed (gamma / integ stack only)

Fail-closed: the seed refuses unless `IDP_SYNTHETIC_SEED=1` **and** the
`APP_URL` issuer host is allowlisted (`idp-dev.amtgard.com`, `localhost`,
`127.0.0.1`) **and** is not the prod issuer (`idp.amtgard.com`). Gamma
requires https. Refusal happens before any DB connection.

```bash
IDP_SYNTHETIC_SEED=1 \
IDP_SYNTHETIC_PASSWORD=<from vault> \
IDP_SYNTHETIC_CLIENT_SECRET=<alphanumeric, from vault> \
php bin/seed-synthetic.php
```

Creates or converges:

- user `synthetic@example.invalid` with a local password login,
- canonical username claim `synthetic-gate` (`source='synthetic'`),
- confidential client `synthetic_gate`, `is_dev=1`,
  `requires_username_claim=1`, no IAM service, redirect
  `$APP_URL/synthetic-gate/callback`.

The account holds no policy claims and no admin; if it ever gains policy
claims, the seed refuses (`policy_claims_present`) instead of converging
a privileged account. Re-running with a new password/secret rotates them;
re-running unchanged is a no-op. Optional overrides:
`IDP_SYNTHETIC_USERNAME`, `IDP_SYNTHETIC_EMAIL` (must stay
`@example.invalid`), `IDP_SYNTHETIC_CLIENT_ID`,
`IDP_SYNTHETIC_REDIRECT_URI`. Output is one JSON line; secrets are never
printed.

## Gate

```bash
IDP_SYNTHETIC_PASSWORD=<from vault> \
IDP_SYNTHETIC_CLIENT_SECRET=<from vault> \
php bin/synthetic-gate.php https://idp-dev.amtgard.com
```

Base URL defaults to `IDP_SYNTHETIC_BASE_URL`, then `APP_URL`; the target
must pass the same allowlist (never prod). The gate asserts, in order:
discovery issuer matches the base URL; JWKS non-empty; signed host
registry document verifies against JWKS (serial reported); local login;
authorize — claim gate if unclaimed (first run), approve unless consent
is already recorded — capturing `code`+`state` without following the
callback; token exchange; id_token signature via JWKS with `iss`, `aud`,
`nonce`, and `preferred_username` matching; userinfo
`preferred_username` + `sub`. Output is one JSON line of checks; exit
code is non-zero with a stable `reason` on failure. Credentials, codes,
and tokens are never printed or logged.

## Notes

- Client secrets must stay alphanumeric-only (League does not urldecode
  Basic credentials).
- The claim is seeded up front, so a normal gate run reports
  `claim_gate: not_encountered`. The gate still walks the claim page if
  it ever encounters it (e.g. after an admin tombstone/reset), claiming
  the configured username through the ordinary claim form.
- Prod rollout of the identity registry is a separate decision; this
  tooling must never be seeded there, and the gate refuses prod targets.
