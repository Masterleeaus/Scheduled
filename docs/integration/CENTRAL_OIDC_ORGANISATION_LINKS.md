# Scheduled: Central sign-in and organisation-scoped account links

Scheduled signs people in through Central's Logto at `https://auth.titanzero.io/oidc`. The app host is `https://app.scheduledat.work`. This page describes the trust boundary and the settings. It does not certify production-ready SSO; see "What is still open" at the end.

## Settings
Central's setup tool (`tools/logto-provision` in the Central repository) writes `scheduled.env`. Scheduled reads those names directly, so the file can be copied in as is. The example files (`.env.example`, `core/.env.example`) list every key it produces, with secrets left empty:

| Key | Meaning |
| --- | --- |
| `TITAN_CENTRAL_ORIGIN` | Central's web origin (`https://titanzero.pro`): company list and access check |
| `TITAN_OIDC_ISSUER` / `TITAN_OIDC_JWKS_URI` | Logto issuer and its key set; every endpoint must be on the issuer origin |
| `TITAN_OIDC_CLIENT_ID` / `TITAN_OIDC_CLIENT_SECRET` | the Scheduled web application in Logto |
| `TITAN_OIDC_REDIRECT_URI` | must end in `/auth/titan/scheduled/callback` |
| `TITAN_OIDC_POST_LOGOUT_REDIRECT_URI` | same origin as the callback |
| `TITAN_OIDC_RESOURCE` | `urn:titan-central:app:scheduled`, sent at sign-in to get a JWT access token |
| `TITAN_OIDC_SCOPES` | `openid profile email` |
| `TITAN_SERVICE_*` | machine-to-machine client; token requests send `resource` and `scope=service:call` |

Central's contract names (`TITAN_PRODUCT_ID`, `TITAN_DEPLOYMENT_MODE`, `TITAN_PRODUCT_DATABASE_URL`, `TITAN_OIDC_AUDIENCE`, `TITAN_CENTRAL_PROBE_URL`, `TITAN_CENTRAL_EVENTS_URL`) are listed too. Scheduled's own switches stay `CENTRAL_SIGNIN_ENABLED`, `CENTRAL_EVENTS_ENABLED`, `CENTRAL_EVENTS_ORGANISATION_ID` and `CENTRAL_EVENTS_HMAC_SECRET`. Sign-in is off until `CENTRAL_SIGNIN_ENABLED=true`.

Routes: `GET /auth/titan/scheduled/start`, `GET /auth/titan/scheduled/callback`, `POST /auth/titan/scheduled/logout`.

## Trust boundary
1. Scheduled verifies the ID token signature (RS256, ES256, ES384 or EdDSA), issuer, audience (the client id), nonce, subject and expiry. It also requires a JWT access token for `urn:titan-central:app:scheduled` with the same subject.
2. The company is **not** taken from a token claim, query string, form field, email address or the local user's company. It comes only from Scheduled's approved links for the verified issuer and subject (hashed), excluding revoked links.
3. No approved link: sign-in is refused. Exactly one company: that company is used. More than one: the person is sent to Central's company list (`/auth/central/start`); Scheduled never picks a company itself.
4. Before a session is issued, Scheduled asks Central's access check (`GET /v1/access/check`) for `session:open` with the person's access token. 403 refuses; 401 asks for sign-in again; anything else (including 429, 503 and transport errors) fails closed. `bookings:read` is asked at the same time and stored; the booking catalogue and management routes require it.
5. The access token is not stored in the session. Entitlements are rechecked by signing in again when the token expires, and at least hourly.
6. Existing unscoped approved links receive a NULL company in additive migration `2026_11_15_000004`. NULL matches nothing; no automatic assignment from email is performed. A trusted administrator must establish Central membership, prove ownership of an existing Scheduled user and explicitly assign `central_organisation_id`. Each company needs its own approved link.

## Session revocation
- Central sends `session_revoked.v1` (source `central`, payload `applicationId`, `logtoSubject`, `generation`) to `POST /api/central/events`, signed with the shared HMAC secret. Events for other application ids are ignored.
- Scheduled records the highest generation per company and subject in `central_session_revocations` (migration `2026_12_13_000001`, subject stored as SHA-256).
- The `central.session` middleware on every signed-in route ends any Central session whose generation is lower than the recorded one, and also ends sessions past their recheck time. A database error answers 503 rather than letting the session through.

## Sign-out
Local sign-out happens first. For a Central session, the person is then sent to Logto's `end_session_endpoint` with `client_id` and `post_logout_redirect_uri`.

## DB schema and release safety
- Migrations 000004 and `2026_12_13_000001` are additive and in the strict initial feature migration registry. Do not run them against a production database without an approved backup and migration rehearsal.
- Native PostgreSQL migration, pre-existing MySQL installs and live two-company membership tests remain separate acceptance requirements. See Scheduled #5, #7, #15, #49 and Central #82.

## What is still open
- Central's access check must accept `application=scheduled` (Central #100). Until then every sign-in fails closed.
- The `scheduled_*` plans must grant `session:open` and `bookings:read`.
- Central's company list cannot yet hand the chosen company back to a product (Central #186, #32). A person linked to several companies is sent there but cannot yet come back to Scheduled with a choice.
- Central needs an outbox route for `session_revoked` to `https://app.scheduledat.work/api/central/events` with the shared secret.
- On the server: run the setup tool, use RS256 signing keys in Logto (Central's own verifiers require it), run the migrations, set `CENTRAL_EVENTS_*`, and turn on `CENTRAL_SIGNIN_ENABLED` only after a staging sign-in.
