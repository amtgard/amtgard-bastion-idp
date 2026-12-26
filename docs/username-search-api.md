# Global people search API (relying parties)

`GET /resources/client/usernames/search?q=<prefix>`

Server-to-server partial search for hosts tagging people who may
not be local members yet (first consumer: Rhorho story
participants, staging/dev). Backed by the denormalized
`user_search_index` table — just names:
`search_key, username, name, email, primary_home`, with indexes
on the searchable keys (username, name, email) for prefix search.

- **Auth:** HTTP Basic with a registered confidential OAuth
  client's id/secret (`ConfidentialClientCredentialMiddleware`;
  no `iam_service` namespace required). Hosts call it
  server-side with their existing IDP client credentials.
- **Query:** `q` is a prefix (min 2 chars) matched against
  claimed username, name / name word, or email. **Email is a
  search key only and is never returned.**
- **Results:** at most 10, claimed usernames only
  (reserved/tombstoned/unclaimed never surface):

  ```json
  {"usernames": [{"username": "megiddo", "name": "Noah S",
                  "primary_host": "staging.rhorho.net"},
                 {"username": "synthetic-gate", "name": null,
                  "primary_host": null}]}
  ```

  `primary_host` is the primary-home domain. Primary home is
  **always public when set** (kingdom/host affiliation is public
  in ORK; there is no private/public toggle — Noah 2026-12-26):
  present whenever a primary host is set and that host is active
  (same rule as the `amtgard_primary_home` id_token/userinfo
  claim), regardless of the deprecated
  `users.primary_home_visibility` column; otherwise null. No
  email or user id is returned.
- **Errors:** 400 missing/too-short/invalid prefix, 401 bad or
  missing client credentials, 429 per-client rate limit
  (300/minute fixed window, in-process abuse brake).
- **Index consistency:** triggers on `users`, `username_claims`,
  and `hosts` recompute index rows from the primary tables
  (procedure `rebuild_user_search_index`); the migration
  backfills all users. `bin/reconcile-user-search-index.php
  --check` reports drift (exit 1), `--fix` rebuilds the
  projection; schedule `--check` periodically and alert on
  drift. Gamma/dev first; prod rollout is a separate decision.
- **Consumer rules:** dedupe against local members with the
  same canonical username (one person, one reference); store
  `primary_host` as a snapshot, re-verify exact match at tag
  time; degrade to local results when the IDP is unreachable.
