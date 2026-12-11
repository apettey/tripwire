# API password login and statistics endpoint removed

**Date:** 2026-12-11

## Description

Upstream's REST API login with the account password (HTTP Basic, `api/auth.php`) and its `/api/statistics` endpoint are
removed. The login had been off by default since 2026-10-12 (personal API tokens replace it), had no rate limit, and its mask
check had a SQL operator-precedence bug and no alliance check; `statistics` could only be reached through it and its
character filter never worked (`IN (:characterIN)` bound as one string). Less old code reachable from the internet.

## Settings

No toggle: removes a server option. `TRIPWIRE_API_PASSWORD_AUTH` is gone; a server that still sets it just ignores it.

## Change

- Deleted `api/auth.php` and `api/statistics/get.php`; `public/api.php` no longer routes `statistics` (one block, CRLF kept).
- `api/token-auth.php`: a request without `Authorization: Bearer` gets 401 (`WWW-Authenticate: Bearer`), whatever the path.
  `api_password_auth_enabled()` removed from `api/tokens.inc.php`.
- `TRIPWIRE_API_PASSWORD_AUTH` removed from `docker/config.php`, `.env.example`, both compose files and `docker/README.md`
  (REST API section rewritten for one login).
- Unchanged: tokens, `/api/v1`, and the old `/api/signatures`, `/api/wormholes`, `/api/comments` with a token.
  `password_hash.php` stays (`login.php`, `register.php`, `options.php` use it).
- Tests: `tests/api_tokens_test.php` drops the switch checks and checks Basic (also on `statistics`) is 401;
  `tests/mask_access_test.php` section 6 and the `api/auth.php` block in `tests/mask_admins_test.php` replaced (token access and
  blocking are covered by `api_tokens_test.php`).
- Anyone with an old password script: create a token in Settings > General > API tokens.
