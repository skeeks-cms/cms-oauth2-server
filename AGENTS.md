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

## Consent

Client registration is open on purpose (MCP clients register themselves), so a
registered client proves nothing about who it is. What protects a signed-in
user is the consent screen of `OauthController::actionAuthorize`:

- GET validates the request and shows the screen; it never issues a code for
  a new consent. The code is issued only by the POST of the "allow" button,
  with CSRF validation (`beforeAction` turns it on for `authorize` only; the
  machine endpoints `register` and `token` stay without it).
- The screen carries the whole authorization request as a value signed with
  a key derived from `request.cookieValidationKey` and bound to the user and
  the time (`OauthConsentService::sign()` / `read()`). The code is issued from
  that value, never from the parameters of the POST; the query string of the
  form must still match it. The request is validated again at the
  confirmation (the client may be switched off meanwhile). The value is not
  single-use: a repeated POST needs the same browser session and its CSRF
  token and can only send another code to the address that was shown.
- Anything but `decision=allow` is a refusal: `error=access_denied` with the
  `state` goes to the redirect URI.
- The screen shows the host of the redirect URI as the main fact ("where the
  key goes"), the client name as an unverified label, the site, the user, the
  scopes in words and the term. A loopback redirect URI is shown as "an
  application on this computer".
- The page is standalone (`views/oauth/consent.php`): no layout, asset
  bundles, widgets or counters; it is returned as the response `content`, so
  response handlers that append markup to HTML data leave it alone. Headers:
  `X-Frame-Options: DENY`, a Content-Security-Policy with `default-src 'none'`,
  `frame-ancestors 'none'` and a nonce for its one inline style and script,
  `Cache-Control: no-store`, `Referrer-Policy: no-referrer`. Do not move it
  into a site or cabinet layout and do not add outside resources.
- A guest is sent to sign in and returns to the same request (GET and POST).
  The sign-in address gets `for=app`: the page (`skeeks/cms-theme-unify-v2`,
  `modules/cms/auth/login`) then keeps the return address of the session and
  has no site header and footer, an application opens it in a small window.
  Without the word that page replaces the return address with the cabinet.
- A login on behalf of a user («Войти как пользователь») never reaches the
  screen: `skeeks/cms` denies the route `cms/oauth/authorize`, and the
  controller checks `impersonation->isActive()` itself. Keep both the screen
  and its confirmation on the action `authorize`: a new action id would fall
  out of that route list.

### Remembered consent

A given consent is remembered (`cms_oauth_consent`, `consentLifetime`, 90 days)
only for a client whose redirect URI is loopback (`http://127.0.0.1` or
`http://localhost`), and only for the same user, client, redirect URI,
resource and not wider scopes. Such a repeated request is answered without
the screen.

A client with a web redirect URI is asked every time. Reason: a web client
may be one registration shared by many users of a service; a silent answer
would let another user of that service start a flow and get the victim's code
delivered to the service under the attacker's session. A loopback code
reaches only the victim's own computer and is useless without the client
secret and the PKCE verifier, which the author of a link does not have.

A known `client_id` cannot be reused with another address: redirect URIs are
fixed at registration and compared as exact strings.

Revoking a connection deletes its remembered consent. The connection list of
the profile also shows a remembered consent that has no live token.

### Own applications

An application the owner of the installation made and declared is shown a
short consent screen in its own words (`OauthOwnAppService`, the branch
`$ownApp` of `views/oauth/consent.php`) instead of the screen for unknown
self-registered applications.

```php
'oauth2Server' => ['ownApps' => ['<client_id>' => [
    'title' => 'Войти в …',                 // the heading and the page title
    'access' => ['Сайт {site} получит …'],  // what the application gets; required
    'notes' => ['…'],                       // who else sees it and the like
    'revoke' => '…',                        // how a person ends the access
    'redirectUris' => ['https://…/return'], // exact strings
    'resource' => '<resource id>',          // a key of `resources`, or its URI
    'scopes' => ['…'],                      // all of them must be scopes of that resource
    'allowLocalHttp' => false,              // true only on a development stand
]]],
```

- Only this configuration makes an application own, by its `client_id`.
  Nothing a client sends at registration or in a request does, and nothing
  stored with the client in the database does: its name, scopes and redirect
  URIs are not read to decide it. A `client_id` that starts with the prefix of
  self-registered clients is never own, even when it is listed.
- The short screen is shown only when everything matches: the `client_id`,
  the redirect URI is one of `redirectUris` as an exact string and is https
  (http on `localhost`/`127.0.0.1` only with `allowLocalHttp`), the resource
  is the declared one and every requested scope is declared. One mismatch, a
  missing title or missing words about the access — the strict screen, never
  an error.
- The server itself always shows the address of the site (the host of the
  redirect URI, with an unusual port) and the account; the words come from
  the configuration with the marks `{site}` and `{server}` and are plain
  text. The package knows no application by name: the consumer package
  declares the words next to its `resources` and is responsible for every
  sentence being true.
- It changes the words only. GET issues nothing, the code comes from the
  signed request by POST with CSRF, the headers, PKCE, the ban for a login on
  behalf of a user and the rule of the remembered consent are those of every
  client: an own application with a web address is asked at every sign-in.
- "Войти под другой учётной записью" is a decision of the screen
  (`decision=switch`): POST with CSRF and the signed request of the person,
  never a link. It ends the login and sends the browser to the sign-in page
  (`for=app`); the return address is the same authorization request, built by
  the server from the signed value, so there is nothing to redirect elsewhere.
  The new account passes every check from the start. The decision is the
  value of the pressed button; no hidden field carries a decision, because
  clients and tests copy the hidden fields of the page.
- A consumer that adds `ownApps` needs a server that has the property
  (1.0.5): an older server fails on an unknown property of the component.

### Registration limits

`OauthClientService`: at most `registrationLimitPerIp` registrations per hour
from one address (`cms_oauth_client.registered_ip`) and
`registrationLimitPerDay` per day on the site (HTTP 429); a client name is
stored as one bounded line of text; redirect URIs with user info or a
fragment are refused. Every registration also removes dynamically registered
clients (`client_id` starting with `oauth_`) older than `unusedClientLifetime`
that never received a token. Clients of other packages use other prefixes and
are never cleaned up.

### Tokens issued without the screen

Packages that issue access by their own server code write token rows
directly and do not pass through `authorize`: `skeeks/cms-ai-service`
(`RunCredentials`, client `skeeks-ai-service` without redirect URIs) and
`skeeks/cms-quick-sites` (`AgentKeys`, switched-off clients `qs-agent-*`).
Token validation does not look at consents, so these paths are not affected.
Neither client can open the screen: one has no redirect URI, the other is
not active.

### Scope names

`config/scope-labels.php` gives display names of scopes for the screen and
the profile; `oauth2Server.scopeLabels` adds or replaces them. This list is
presentation only: it never validates or grants a scope, and a scope without
a name is shown by its technical name, never hidden.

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
- Never issue an authorization code in answer to GET unless a remembered
  consent covers the request; never remember a consent for a web redirect URI.
- Never take the client, redirect URI, scopes, resource or PKCE challenge of a
  confirmation from POST parameters: only from the signed request.
- The code that works before its migration: `supportsConsentMemory()` and
  `hasAttribute('registered_ip')` guard everything the consent migration adds.
- Never decide that an application is own from anything but `ownApps`; never
  show the short screen when a part of the request is outside its declaration.
- No hidden field of the consent page is named `decision`.
- Do not add `.idea/` to Git.

## Verification

- Verify authorization-server and protected-resource metadata.
- Verify tokens cannot be used for another resource or without required scopes.
- Verify dynamic registration rejects unsafe redirect URIs and unknown scopes.
- Verify omitted-scope clients can reauthorize for newly registered resource
  scopes and explicit-scope clients cannot.
- Run `php tests/consent.php <vendor/autoload.php>`: the controller, services
  and view on a private SQLite database (182 checks; section 15 — own
  applications, each condition broken on purpose).
- On a local stand with `skeeks/cms-mcp` run `php tests/consent-http.php`
  (see its header; 59 checks): the screen, the full exchange, REST and MCP
  calls, refresh, revocation from the profile. Never against production.
- Check the migration up → down → up on MariaDB (SQLite cannot drop a column).
- Validate Composer JSON and PHP syntax when a PHP runtime is available.
- Use `ast-index` before raw search for SkeekS vendor symbols.

## Modal login of an own application

Exception to frame-ancestors 'none' above. Only an own app explicitly enabled
with modalLogin, on its exact registered HTTPS origin, may frame login and
consent. The decision is repeated after validating the signed POST. Do not
allow arbitrary origins, wildcard subdomains or dynamic clients. The CMS
widget handles passwords, codes, consent and throttling. Its AJAX requests
must use the same ModalSession and CSRF as the frame. Test the cross-origin
widget with the frame-safe yii2-sx Window.js and with storage unavailable.
