# SkeekS CMS OAuth2 Server

OAuth 2.1 authorization-code server with PKCE, dynamic client registration,
resource indicators and scoped bearer tokens for SkeekS CMS integrations.

The package is transport-neutral. Consumers such as `skeeks/cms-mcp` register
their resources and scopes through the `oauth2Server.resources` configuration.

See `AGENTS.md` for mandatory engineering rules and `docs/architecture.md` for
the package boundary and resource-registration model.
