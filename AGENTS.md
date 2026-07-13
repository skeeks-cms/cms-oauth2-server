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

## Invariants

- Do not hardcode `/cms/mcp`, MCP tool names or MCP scopes in OAuth classes.
- Let consumers register resources and scopes through `oauth2Server.resources`.
- Keep authorization code flow with PKCE S256; do not reintroduce plain PKCE.
- Store client secrets, authorization codes and access tokens only as hashes.
- Validate client, redirect URI, scopes, PKCE verifier and resource indicator.
- Bind access tokens to their requested resource and scopes.
- Consume authorization codes atomically to prevent replay.
- Keep OAuth controllers, models and migrations out of `skeeks/cms`.
- Preserve historical migration class names already present in migration history.
- Do not add `.idea/` to Git.

## Verification

- Verify authorization-server and protected-resource metadata.
- Verify tokens cannot be used for another resource or without required scopes.
- Verify dynamic registration rejects unsafe redirect URIs and unknown scopes.
- Validate Composer JSON and PHP syntax when a PHP runtime is available.
- Use `ast-index` before raw search for SkeekS vendor symbols.
