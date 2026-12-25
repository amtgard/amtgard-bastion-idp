# Host registry document — consumer contract

`GET /.well-known/amtgard-host-registry.json` on the IDP issuer
(e.g. `https://idp-dev.amtgard.com` on gamma) is the signed directory
of Amtgard hosts (identity registry design §4.3,
`agent/cursor/identity-registry/design.md`). It is a federation
allowlist source, **never authorization**: registry standing grants
nothing inside a host. Join policy, groups, and admin remain
local-grant only, and the IDP operator cannot elevate themselves on a
host they do not operate.

There is no unsigned variant. An unsigned copy would invite consumers
to skip verification, so the only published form is the JWS.

## Wire format

- Body: JWS compact serialization, `Content-Type: application/jose`.
- Header: `alg` is the IDP signing algorithm (`ES256`; `RS256` only
  during a key-overlap window), `kid` is the RFC 7638 thumbprint of
  the current IDP key, and `typ` is exactly
  `amtgard-host-registry+jwt`.
- Payload claims:
  - `iss` — the IDP issuer (pin this; do not accept any other).
  - `aud` — exactly `amtgard-host-registry`. Together with `typ`,
    this separates the document from id_tokens and authorization
    JWTs: neither can be replayed as the other.
  - `serial` — monotonic registry serial; every host mutation
    increments it. Persist the last verified serial and reject a
    document whose serial goes backwards (rollback/replay).
  - `iat`, `exp` — issued-at and expiry, `exp = iat + 24h`.
  - `hosts[]` — entries with `domain`, `display_name`, `community`,
    `environment` (`prod`|`staging`), `status`
    (`active`|`suspended`|`removed`), `status_reason`,
    `status_changed_at`, `join_policy`
    (`open`|`approval`|`invite_only`, **declared by the host**; the
    registry publishes it, does not set it), endpoint fields
    (`flarum_url`, `matrix_server_name`, `matrix_homeserver_url`,
    `mas_issuer`, `element_url`), `admin_contact` (role address),
    `client_ids`, `signing_key_fingerprint`, `updated_at`.
    `pending` hosts are never published. Suspended and removed hosts
    **are** published, precisely so allowlist generators drop them on
    the next pull.
- `Cache-Control: public, max-age=300`, `ETag: "<serial>"`;
  `If-None-Match` with the current serial answers `304`.

For a human peek at a fetched document (never for trust decisions):

```sh
curl -s https://idp-dev.amtgard.com/.well-known/amtgard-host-registry.json \
  | cut -d. -f2 | tr '_-' '/+' | base64 -d 2>/dev/null | jq .
```

## Verification (all required, fail closed)

The reference implementation is
`src/Services/Host/HostRegistryDocumentVerifier.php`; host-side
tooling in other languages must enforce the same checks:

1. Fetch the issuer's `/.well-known/jwks.json`; the document's `kid`
   must be published there and the signature must verify with that
   key. Any tampering with header, payload, or signature rejects.
2. Header `typ` is exactly `amtgard-host-registry+jwt` and `alg` is
   `ES256` or `RS256` (the alg the JWKS advertises for that `kid`).
3. Payload `aud` is exactly `amtgard-host-registry` and `iss` is
   exactly the pinned issuer.
4. `exp` is in the future, `iat` is not in the future (small
   clock-skew allowance), and `exp - iat` is at most 24h.
5. `serial` is a non-negative integer and not less than the last
   verified serial.
6. Every host entry has a valid domain, a known `environment`, a
   published `status`, and a known `join_policy`.

On any failure: keep the last verified allowlist, log loudly, and
retry on the normal schedule. Never fall back to an unverified copy,
and never widen the allowlist because verification failed.

Key rotation is announced by the JWKS itself: pin issuer + JWKS URL,
accept the keys the JWKS publishes (current first, previous during
overlap), and fail closed outside published rotation. The registry
document is signed with the IDP token key in v1; a dedicated registry
key is a recorded follow-up (design §4.3).

## Caching and expiry

Poll with `If-None-Match: "<serial>"` to get cheap `304`s, but note
the ETag tracks only the serial while `exp` is `iat + 24h`: a cached
copy can expire while its serial is still current. Once the cached
copy nears `exp`, refetch **unconditionally** (no `If-None-Match`)
and verify the fresh document before use.

## Allowlist derivation

```text
federation_domain_whitelist :=
    domains of entries with status = active
    AND environment = <the consumer's environment>
    MINUS local blocks
```

- Staging hosts never enter a prod allowlist, and vice versa:
  consumers filter on `environment`, always.
- Suspended/removed entries drop out automatically; that is why they
  are published instead of omitted.
- Local subtraction is sovereign: a host may block any registry
  domain locally. Local addition confers no registry standing: a
  domain a host allowlists on its own is not thereby a registry host.
- The registry never sets join policy. `join_policy` in an entry is
  the host's own declaration, published for display/discovery.

`HostRegistryDocumentVerifier::allowlistDomains()` implements this
derivation for PHP consumers.
