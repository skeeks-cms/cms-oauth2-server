# SkeekS CMS OAuth2 Server agent instructions

Read this file completely before changing authorization behavior.

## Package boundary and resource model

`skeeks/cms-oauth2-server` is a generic OAuth 2.1 authorization server for
SkeekS CMS integrations. It owns OAuth controllers, models, migrations, client
registration, authorization codes and access-token validation.

Keep the package transport-neutral. Consumer packages register independent
protected resources and scopes through configuration:

```php
'oauth2Server' => [
    'resources' => [
        'example-api' => [
            'route' => ['/api/v1'],
            'scopes' => ['example.read', 'example.write'],
        ],
    ],
],
```

The MCP package is only one consumer. Future REST APIs must be able to register
resources without changing OAuth controller code. Public endpoints remain under
`/cms/oauth/*`; standard metadata is exposed through well-known routes.

The package extends the existing CMS admin profile through the `admin-profile`
controller map. The "Connected applications" action lists only the current
user's active OAuth connections. Revocation actions must be POST-only, retain
CSRF protection and scope every update by `cms_user_id`; users must never be
able to inspect or revoke another user's tokens. Revoking a connection must
also consume that user's outstanding authorization codes for the same client.

## Invariants

- Do not hardcode `/cms/mcp`, MCP tool names or MCP scopes in OAuth classes.
- Let consumers register resources and scopes through `oauth2Server.resources`.
- Keep authorization code flow with PKCE S256; do not reintroduce plain PKCE.
- Store client secrets, authorization codes, access tokens and refresh tokens only as hashes.
- Never display token hashes, client secret hashes, authorization codes or raw
  access tokens in the connected-applications interface.
- Validate client, redirect URI, scopes, PKCE verifier and resource indicator.
- Bind access tokens to their requested resource and scopes.
- Treat a dynamically registered client with an omitted `scope` field as
  following the server's current supported scopes. This lets the same client
  request newly added resource scopes during a later authorization flow.
- Treat a dynamically registered client with an explicit `scope` field as
  fixed; it must never gain scopes outside that registered allow-list.
- Never add newly introduced scopes to an already issued access token. The
  client must run authorization again so the user deliberately receives a new
  scoped token.
- The scope-mode migration marks legacy registrations as `dynamic`, because
  registrations created before this distinction cannot reveal whether their
  stored scope snapshot was explicit. Operators that intentionally maintained
  a restricted legacy client must set its `scope_mode` to `fixed`.
- Consume authorization codes atomically to prevent replay.
- Rotate refresh tokens atomically. A refresh token can be consumed only once.
- Treat reuse of a consumed refresh token as a compromised session and revoke
  its complete refresh-token family together with all related access tokens.
- Revoking a user connection must revoke its access tokens, refresh tokens and
  outstanding authorization codes in one transaction.
- Keep OAuth controllers, models and migrations out of `skeeks/cms`.
- Preserve historical migration class names already present in migration history.
- Do not add `.idea/` to Git.

## Verification

- Verify authorization-server and protected-resource metadata.
- Verify tokens cannot be used for another resource or without required scopes.
- Verify dynamic registration rejects unsafe redirect URIs and unknown scopes.
- Verify omitted-scope clients can reauthorize for newly registered resource
  scopes and explicit-scope clients cannot.
- Validate Composer JSON and PHP syntax when a PHP runtime is available.
- Use `ast-index` before raw search for SkeekS vendor symbols.
