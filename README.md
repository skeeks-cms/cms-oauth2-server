# SkeekS CMS OAuth2 Server

OAuth 2.1 authorization-code server with PKCE, dynamic client registration,
resource indicators and scoped bearer tokens for SkeekS CMS integrations.

Authorization-code exchanges issue rotating refresh tokens. Clients can use
`grant_type=refresh_token` to renew access without another browser login.
Refresh-token reuse revokes the complete token family and its access tokens.
Raw access and refresh tokens are never stored or displayed.

The authorization server metadata advertises both `authorization_code` and
`refresh_token` grants. A client registers once, stores its `client_id` and
`client_secret`, completes PKCE authorization for a configured resource, and
then persists the returned refresh token in its operating-system credential
store. Every successful refresh returns a replacement refresh token; the old
value must be discarded immediately.

## Consent screen

A signed-in user who opens an authorization link sees a consent screen: which
address will receive the access key, what the application calls itself (an
unverified label), the site and the user, the requested rights in words and
the term. The authorization code is issued only after the user presses
"Разрешить" (a POST with a CSRF token and a signed copy of the request);
"Отказать" returns `error=access_denied` to the client. A link alone never
gives access.

A consent is remembered for 90 days only for an application on the user's own
computer (loopback redirect URI), for the same client, user, redirect URI,
resource and not wider rights. Applications that return to a web address are
asked every time. A user sees and revokes connections in the profile,
"Подключённые приложения"; a revocation works at once and forgets the consent.

Client registration stays open and is limited: 30 registrations per hour from
one address, 300 per day on a site; clients that never received a token are
removed after a day. Settings of the `oauth2Server` component:
`consentLifetime`, `consentRequestLifetime`, `registrationLimitPerIp`,
`registrationLimitPerDay`, `unusedClientLifetime`, `scopeLabels`.

### Own applications

A site or service of the installation's owner that signs people in here can
be declared in the configuration (`oauth2Server.ownApps`, by `client_id`).
Its sign-in then shows a short screen in the application's own words — who
signs in, which site, what it gets, "Продолжить" and "Отмена", and a way to
sign in as another person — instead of the screen for unknown applications.
The short screen appears only for the declared redirect URIs (https),
resource and scopes; any other request of the same client, and any client
that registered itself, gets the ordinary strict screen. Everything else is
the same: the confirmation, CSRF, no framing, PKCE, and the screen at every
sign-in for a web address. See `AGENTS.md`, "Own applications".

After updating the package run the site migrations (`cms/migrate`). Until
they run the screen already works; only remembering a consent and the
per-address registration limit wait for the migration.

The package is transport-neutral. Consumers such as `skeeks/cms-mcp` register
their resources and scopes through the `oauth2Server.resources` configuration.

See `AGENTS.md` for architecture, resource registration and mandatory
engineering rules for AI agents.

## Вход на странице своего продукта

В настройках oauth2Server.ownApps для каждого своего клиента укажите
modalLogin = true, точные redirectUris по HTTPS, ресурс, права и текст доступа.
Нужны штатный виджет входа Unify и версия yii2-sx с поддержкой окон разных доменов.
Продукт открывает обычный запрос авторизации с PKCE в iframe и добавляет
sx_modal (случайные 32 шестнадцатеричные цифры в нижнем регистре) и при необходимости
theme=dark. Проверяет event.origin, event.source и flow сообщения sx-login-size.
Сервер входа разрешает только источник из проверенного адреса возврата.
Форма работает в отдельном сеансе с cookie Partitioned. Подтверждение прав
остаётся обязательным. Страница возврата продукта проверяет state, обменивает
код на сервере и сообщает своей странице только результат. Оставьте ссылку
на обычный вход в той же вкладке на случай ограничений браузера.
