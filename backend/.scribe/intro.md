# Introduction

Restaurant discovery, recommendations and management for the 2nd District of Batangas.

<aside>
    <strong>Base URL</strong>: <code>http://localhost:8000</code>
</aside>

    Version 1 of the DineAI API. Every endpoint is served under `/api/v1`; `/api/...` without a
    version is an alias of v1 kept for the React app, and isn't listed here.

    <aside><strong>Signing in.</strong> The React app signs in with a session cookie (`POST /api/v1/login`).
    Every other client uses a personal API token: `POST /api/v1/tokens` with an email, password and
    device name, then send `Authorization: Bearer {token}`. Tokens expire (30 days by default), can be
    limited to some abilities, and are revoked with `DELETE /api/v1/tokens/current` or `POST /api/v1/logout`.</aside>

    <aside class="notice"><strong>Abilities.</strong> Each endpoint below says which account types may use it and,
    for API tokens, which ability the token needs (e.g. `favorites:write`). A token never gets abilities
    outside its account's role. See `App\Enums\TokenAbility` for the full list.</aside>

    **Errors** are JSON with a `message` (and `errors` per field for validation failures): 401 not signed in,
    403 not allowed (wrong account type, inactive account, or a token missing an ability: `required_abilities`
    lists what would do), 404 not found, 409 conflicts such as an owner without a restaurant,
    422 invalid input, 429 too many attempts.

