# SkeekS CMS OAuth2 Server agent instructions

Read `docs/architecture.md` before changing authorization behavior.

## Invariants

- Keep this package transport-neutral and reusable outside MCP.
- Do not hardcode `/cms/mcp`, MCP tool names or MCP scopes in OAuth classes.
- Let consumer packages register resources and scopes through `oauth2Server.resources`.
- Keep authorization code flow with PKCE S256; do not reintroduce plain PKCE.
- Store authorization codes and access tokens only as hashes.
- Validate client, redirect URI, scopes, PKCE verifier and resource indicator.
- Consume authorization codes atomically to prevent replay.
- Keep OAuth controllers, models and migrations out of `skeeks/cms`.
- Preserve historical migration class names that may already exist in migration history.
- Do not add `.idea/` to Git.

## Verification

- Verify authorization-server and protected-resource metadata.
- Verify tokens cannot be used for another resource or without required scopes.
- Verify dynamic registration rejects unsafe redirect URIs and unknown scopes.
- Validate Composer JSON and PHP syntax when a PHP runtime is available.
- Use `ast-index` before raw search for SkeekS vendor symbols.
