# Architecture

`skeeks/cms-oauth2-server` provides a generic OAuth 2.1 authorization server for
SkeekS CMS integrations. It owns OAuth controllers, models, migrations, client
registration, authorization codes and access-token validation.

Consumers register protected resources in application configuration:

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

The MCP package is one consumer. Future REST APIs may register independent
resources without changing OAuth controller code.

Public endpoints remain under `/cms/oauth/*`; standard authorization-server and
protected-resource metadata are exposed through well-known routes.

The supported grant is authorization code with PKCE S256. Client secrets,
authorization codes and access tokens are never stored in plaintext. Access
tokens are bound to their requested resource and scopes.
