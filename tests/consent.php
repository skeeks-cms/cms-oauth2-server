<?php
/**
 * Consent screen: isolated scenarios on a private SQLite memory database with a
 * real Yii web application, the real controller, services and view. No site
 * data, no network.
 *
 *   php tests/consent.php <path to vendor/autoload.php>
 */
define('YII_ENABLE_ERROR_HANDLER', false);
require $argv[1];
require dirname($argv[1]).'/yiisoft/yii2/Yii.php';
require dirname(__DIR__).'/src/migrations/m261219_120000__oauth_consent.php';

use skeeks\cms\oauth2\controllers\OauthController;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthAuthorizationCode;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\models\CmsOauthConsent;
use skeeks\cms\oauth2\models\CmsOauthRefreshToken;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use skeeks\cms\oauth2\services\OauthClientService;
use skeeks\cms\oauth2\services\OauthConnectionService;
use skeeks\cms\oauth2\services\OauthConsentService;
use skeeks\cms\oauth2\services\OauthScopeDescriber;

class TestIdentity extends yii\base\BaseObject implements yii\web\IdentityInterface
{
    public $id;
    public $displayName;
    public $email;
    public static function findIdentity($id) { return new self(['id' => (int)$id, 'displayName' => 'Сотрудник <b>'.$id.'</b>', 'email' => 'user'.$id.'@site.test']); }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
    public function getId() { return $this->id; }
    public function getAuthKey() { return 'key-'.$this->id; }
    public function validateAuthKey($key) { return $key === $this->getAuthKey(); }
}
class MemorySession extends yii\web\Session
{
    public $data = [];
    public function init() {}
    public function open() {}
    public function close() {}
    public function getIsActive() { return true; }
    public function getHasSessionId() { return true; }
    public function regenerateID($deleteOldSession = false) {}
    public function get($key, $defaultValue = null) { return $this->data[$key] ?? $defaultValue; }
    public function set($key, $value) { $this->data[$key] = $value; }
    public function remove($key) { $value = $this->data[$key] ?? null; unset($this->data[$key]); return $value; }
    public function has($key) { return isset($this->data[$key]); }
    public function destroy() { $this->data = []; }
}
class TestRequest extends yii\web\Request
{
    public $testMethod = 'GET';
    public $testIp = '203.0.113.10';
    public $testUrl = '/cms/oauth/authorize';
    public $testHeaders = [];
    public function getMethod() { return $this->testMethod; }
    public function getUserIP() { return $this->testIp; }
    public function getUrl() { return $this->testUrl; }
    public function getIsSecureConnection() { return true; }
    public function getUserAgent() { return 'consent-test'; }
    public function getHeaders()
    {
        $headers = new yii\web\HeaderCollection();
        $headers->set('Accept', 'text/html');
        foreach ($this->testHeaders as $name => $value) { $headers->set($name, $value); }
        return $headers;
    }
    public function getCookies() { return new yii\web\CookieCollection(); }
}
class ImpersonationStub extends yii\base\Component
{
    public $active = false;
    public function isActive(): bool { return $this->active; }
}

const SITE = 'https://site.test';
const REST = SITE.'/cms/rest-api';
const MCP = SITE.'/cms/mcp';

$app = new yii\web\Application(['id' => 'oauth-consent-test', 'basePath' => __DIR__, 'components' => [
    'request' => ['class' => TestRequest::class, 'cookieValidationKey' => 'test-only-key', 'enableCsrfCookie' => false, 'hostInfo' => SITE, 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php'],
    'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
    'cache' => ['class' => yii\caching\ArrayCache::class],
    'session' => ['class' => MemorySession::class],
    'user' => ['class' => yii\web\User::class, 'identityClass' => TestIdentity::class, 'loginUrl' => ['/cms/auth/login'], 'enableAutoLogin' => false],
    'impersonation' => ['class' => ImpersonationStub::class],
    'urlManager' => ['enablePrettyUrl' => true, 'showScriptName' => false],
    'oauth2Server' => [
        'class' => Oauth2ServerComponent::class,
        'resources' => [
            'rest' => ['uri' => REST, 'scopes' => ['cms.content.read', 'cms.content.write', 'cms.task.read', 'x.custom']],
            'mcp' => ['uri' => MCP, 'scopes' => ['cms.content.read']],
        ],
    ],
]]);
Yii::setAlias('@skeeks/cms/oauth2', dirname(__DIR__).'/src');

// The schema as the earlier migrations leave it (their MySQL foreign keys aside), then the migration under test.
$db = $app->db;
$db->createCommand()->createTable('cms_oauth_client', ['id' => 'pk', 'created_at' => 'integer', 'updated_at' => 'integer', 'client_id' => 'string(128) NOT NULL', 'secret_hash' => 'string(255) NOT NULL', 'name' => 'string(255) NOT NULL', 'redirect_uris' => 'text', 'scopes' => 'text', 'scope_mode' => "string(16) NOT NULL DEFAULT 'dynamic'", 'is_active' => 'boolean NOT NULL DEFAULT 1'])->execute();
$db->createCommand()->createTable('cms_oauth_authorization_code', ['id' => 'pk', 'created_at' => 'integer', 'client_id' => 'integer NOT NULL', 'cms_user_id' => 'integer NOT NULL', 'code_hash' => 'string(64) NOT NULL', 'redirect_uri' => 'text', 'scopes' => 'text', 'resource' => 'text', 'code_challenge' => 'string(128)', 'code_challenge_method' => 'string(16)', 'expires_at' => 'integer NOT NULL', 'used_at' => 'integer'])->execute();
$db->createCommand()->createTable('cms_oauth_access_token', ['id' => 'pk', 'created_at' => 'integer', 'client_id' => 'integer NOT NULL', 'cms_user_id' => 'integer NOT NULL', 'token_hash' => 'string(64) NOT NULL', 'scopes' => 'text', 'resource' => 'text', 'expires_at' => 'integer NOT NULL', 'revoked_at' => 'integer', 'refresh_token_family' => 'string(64)', 'last_used_at' => 'integer'])->execute();
$db->createCommand()->createTable('cms_oauth_refresh_token', ['id' => 'pk', 'created_at' => 'integer', 'client_id' => 'integer NOT NULL', 'cms_user_id' => 'integer NOT NULL', 'token_hash' => 'string(64) NOT NULL', 'family_id' => 'string(64) NOT NULL', 'scopes' => 'text', 'resource' => 'text', 'expires_at' => 'integer NOT NULL', 'used_at' => 'integer', 'revoked_at' => 'integer'])->execute();

$checks = 0;
function check($ok, string $message) { global $checks; ++$checks; if (!$ok) { throw new RuntimeException('FAILED #'.$checks.': '.$message); } }
function server(): Oauth2ServerComponent { return Yii::$app->get('oauth2Server'); }
function consents(): OauthConsentService { return new OauthConsentService(['server' => server()]); }
function clients(): OauthClientService { return new OauthClientService(['server' => server()]); }

/** One HTTP request to the controller. $browser is the session of one browser. */
function call(MemorySession $browser, string $action, string $method, array $get = [], array $post = [], array $options = []): array
{
    $app = Yii::$app;
    $app->set('session', $browser);
    $app->set('user', ['class' => yii\web\User::class, 'identityClass' => TestIdentity::class, 'loginUrl' => ['/cms/auth/login'], 'enableAutoLogin' => false]);
    $query = http_build_query($get);
    $request = new TestRequest(['cookieValidationKey' => 'test-only-key', 'enableCsrfCookie' => false, 'hostInfo' => SITE, 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php',
        'testMethod' => $method, 'testUrl' => '/cms/oauth/'.$action.($query !== '' ? '?'.$query : ''), 'testIp' => $options['ip'] ?? '203.0.113.10', 'testHeaders' => $options['headers'] ?? []]);
    $request->setQueryParams($get);
    $request->setBodyParams($post);
    if (isset($options['raw'])) { $request->setRawBody($options['raw']); }
    $app->set('request', $request);
    $app->set('response', new yii\web\Response());
    $controller = new OauthController('oauth', $app);
    try {
        $result = $controller->runAction($action);
    } catch (yii\web\HttpException $e) {
        return ['status' => $e->statusCode, 'error' => $e->getMessage(), 'location' => null, 'body' => '', 'headers' => $app->response->headers, 'data' => null];
    }
    $response = $result instanceof yii\web\Response ? $result : $app->response;
    return [
        'status' => $response->statusCode,
        'location' => $response->headers->get('Location'),
        'body' => is_string($result) ? $result : (string)$response->content,
        'headers' => $app->response->headers,
        'data' => is_array($result) ? $result : null,
        'error' => null,
    ];
}
function login(MemorySession $browser, int $userId): void
{
    Yii::$app->set('session', $browser);
    Yii::$app->set('user', ['class' => yii\web\User::class, 'identityClass' => TestIdentity::class, 'enableAutoLogin' => false]);
    Yii::$app->user->login(TestIdentity::findIdentity($userId));
}
function csrf(MemorySession $browser): string
{
    Yii::$app->set('session', $browser);
    $request = new TestRequest(['cookieValidationKey' => 'test-only-key', 'enableCsrfCookie' => false, 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php']);
    Yii::$app->set('request', $request);
    return $request->getCsrfToken();
}
function register(array $payload, array $options = []): array
{
    return call(new MemorySession(), 'register', 'POST', [], $payload, $options);
}
function pkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}
function authorizeQuery(array $client, string $redirect, string $challenge, array $extra = []): array
{
    return array_merge(['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => $redirect, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => REST, 'state' => 'st-1'], $extra);
}
function field(string $html, string $name): ?string
{
    return preg_match('~name="'.preg_quote($name, '~').'" value="([^"]*)"~', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null;
}
function locationParams(?string $location): array
{
    parse_str((string)parse_url((string)$location, PHP_URL_QUERY), $params);
    return $params;
}
function codes(): int { return (int)CmsOauthAuthorizationCode::find()->count(); }
function exchange(array $client, string $code, string $redirect, string $verifier, string $resource = REST): array
{
    return call(new MemorySession(), 'token', 'POST', [], ['grant_type' => 'authorization_code', 'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'], 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier, 'resource' => $resource]);
}

// ---------------------------------------------------------------------------
// 1. Code installed before the migration: the screen works, nothing is remembered.
// ---------------------------------------------------------------------------
check(!server()->supportsConsentMemory(), 'consent memory must be off before the migration');
$web = register(['client_name' => 'Web app', 'redirect_uris' => ['https://app.example/cb']]);
check($web['status'] === 201 && strpos($web['data']['client_id'], 'oauth_') === 0, 'registration works before the migration');
$web = $web['data'];
$alice = new MemorySession();
login($alice, 10);
[$verifier, $challenge] = pkce();
$screen = call($alice, 'authorize', 'GET', authorizeQuery($web, 'https://app.example/cb', $challenge));
check($screen['status'] === 200 && $screen['location'] === null && codes() === 0, 'GET shows the screen and issues no code before the migration');
$allow = call($alice, 'authorize', 'POST', authorizeQuery($web, 'https://app.example/cb', $challenge), ['_csrf' => csrf($alice), 'consent_request' => field($screen['body'], 'consent_request'), 'decision' => 'allow']);
check($allow['status'] === 303 && isset(locationParams($allow['location'])['code']), 'allow issues a code before the migration');
CmsOauthAuthorizationCode::deleteAll();

// ---------------------------------------------------------------------------
// 2. Migration: up and a repeated up (SQLite cannot drop a column: up → down → up
//    is checked on MariaDB, see AGENTS.md "Verification").
// ---------------------------------------------------------------------------
$migration = new m261219_120000__oauth_consent(['db' => $db, 'compact' => true]);
ob_start();
check($migration->safeUp() !== false, 'migration up');
check($migration->safeUp() !== false, 'migration up is repeatable');
ob_end_clean();
$db->schema->refresh();
check($db->getTableSchema('cms_oauth_consent') !== null && isset($db->getTableSchema('cms_oauth_client')->columns['registered_ip']), 'the consent table and the registration address exist');
check(server()->supportsConsentMemory(), 'consent memory is on after the migration');

// ---------------------------------------------------------------------------
// 3. Registration: what a client may send.
// ---------------------------------------------------------------------------
check(register(['client_name' => 'x', 'redirect_uris' => ['http://evil.example/cb']])['status'] === 400, 'plain http outside loopback is refused');
check(register(['client_name' => 'x', 'redirect_uris' => ['https://site.test@evil.example/cb']])['status'] === 400, 'a redirect URI with user info is refused');
check(register(['client_name' => 'x', 'redirect_uris' => ['https://app.example/cb#frag']])['status'] === 400, 'a redirect URI with a fragment is refused');
check(register(['client_name' => 'x', 'redirect_uris' => ['javascript:alert(1)']])['status'] === 400, 'a script URI is refused');
check(register(['client_name' => 'x', 'redirect_uris' => array_fill(0, 6, 'https://app.example/cb')])['status'] === 400, 'too many redirect URIs are refused');
check(register(['client_name' => 'x', 'redirect_uris' => ['https://app.example/cb'], 'scope' => 'cms.unknown'])['status'] === 400, 'an unknown scope is refused');
$named = register(['client_name' => "  Claude\u{202E}\n<script>alert(1)</script> ".str_repeat('я', 300), 'redirect_uris' => ['https://app.example/cb']]);
$storedName = CmsOauthClient::findOne(['client_id' => $named['data']['client_id']])->name;
check($named['status'] === 201 && mb_strlen($storedName) <= 100 && strpos($storedName, "\n") === false && strpos($storedName, "\u{202E}") === false, 'a client name is stored as one bounded line');
check(CmsOauthClient::findOne(['client_id' => $named['data']['client_id']])->registered_ip === '203.0.113.10', 'the registration address is stored');
check(clients()->normalizeName(['array']) === '' && clients()->normalizeName("\xff\xfe") === '', 'a name that is not text is dropped');
check(clients()->describeRedirectUri('https://App.Example:8443/cb') === ['host' => 'app.example:8443', 'loopback' => false], 'the host of a web redirect URI is shown with its port');
check(clients()->describeRedirectUri('http://127.0.0.1:51000/cb')['loopback'] === true && clients()->describeRedirectUri('https://127.0.0.1/cb')['loopback'] === false, 'only an http loopback address is an application on this computer');

// ---------------------------------------------------------------------------
// 4. The screen: GET issues nothing, shows the truth, cannot be framed or cached.
// ---------------------------------------------------------------------------
$evil = register(['client_name' => 'Claude <img src=x onerror=alert(1)>', 'redirect_uris' => ['https://attacker.example/steal']])['data'];
[$evilVerifier, $evilChallenge] = pkce();
$before = codes();
$screen = call($alice, 'authorize', 'GET', authorizeQuery($evil, 'https://attacker.example/steal', $evilChallenge));
check($screen['status'] === 200 && $screen['location'] === null, 'GET of a signed-in user answers with the screen, not a redirect');
check(codes() === $before, 'GET creates no authorization code');
check(strpos($screen['body'], 'attacker.example') !== false && strpos($screen['body'], 'sx-oauth-consent__host') !== false, 'the screen names the host that receives the key');
check(strpos($screen['body'], '<img src=x') === false && strpos($screen['body'], 'Claude &lt;img') !== false, 'the client name is escaped');
check(strpos($screen['body'], 'оно не проверено') !== false, 'the client name is marked as not verified');
check(strpos($screen['body'], 'Сотрудник &lt;b&gt;10&lt;/b&gt;') !== false && strpos($screen['body'], 'user10@site.test') !== false && strpos($screen['body'], 'site.test') !== false, 'the screen names the user and the site, escaped');
check(strpos($screen['body'], 'Страницы и публикации') !== false && strpos($screen['body'], 'изменение') !== false && strpos($screen['body'], 'Задачи') !== false, 'scopes are shown in words');
check(strpos($screen['body'], 'x.custom') !== false && strpos($screen['body'], 'особое право') !== false, 'a scope without a description is shown by its name, not hidden');
check(strpos($screen['body'], '90 дней') !== false, 'the screen names the term');
check($screen['headers']->get('X-Frame-Options') === 'DENY' && strpos($screen['headers']->get('Content-Security-Policy'), "frame-ancestors 'none'") !== false, 'the screen cannot be framed');
check($screen['headers']->get('Cache-Control') === 'no-store' && $screen['headers']->get('Referrer-Policy') === 'no-referrer', 'the screen is not cached and sends no referrer');
check(strpos($screen['headers']->get('Content-Security-Policy'), "default-src 'none'") !== false && !preg_match('~<[^>]+\s(src|href)\s*=~i', $screen['body']), 'the screen loads no outside resource');
check(preg_match_all('~<script(?![^>]*nonce=")~', $screen['body']) === 0 && preg_match_all('~<[^>]+\son[a-z]+\s*=~i', $screen['body']) === 0, 'every script carries the nonce and there are no inline handlers');
check(strpos($screen['body'], 'Приложение на этом компьютере') === false && strpos($screen['body'], 'пройдёт без этого вопроса') === false, 'a web client is not presented as a local one and is not promised a remembered consent');
$signed = field($screen['body'], 'consent_request');
check(is_string($signed) && $signed !== '', 'the screen carries the signed request');

// ---------------------------------------------------------------------------
// 5. Confirmation: only a POST with CSRF and the untouched signed request.
// ---------------------------------------------------------------------------
$query = authorizeQuery($evil, 'https://attacker.example/steal', $evilChallenge);
$before = codes();
check(call($alice, 'authorize', 'POST', $query, ['consent_request' => $signed, 'decision' => 'allow'])['status'] === 400, 'POST without a CSRF token is refused');
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => 'wrong', 'consent_request' => $signed, 'decision' => 'allow'])['status'] === 400, 'POST with a wrong CSRF token is refused');
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'decision' => 'allow'])['status'] === 400, 'POST without the signed request is refused');
[$payload, $mac] = explode('.', $signed);
$data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
$data['req']['redirect_uri'] = 'https://other.example/steal';
$forged = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=').'.'.$mac;
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $forged, 'decision' => 'allow'])['status'] === 400, 'a changed signed request is refused');
$data['req']['redirect_uri'] = 'https://attacker.example/steal';
$data['req']['scopes'] = ['cms.content.read'];
$forged = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=').'.'.$mac;
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $forged, 'decision' => 'allow'])['status'] === 400, 'changed scopes in the signed request are refused');
foreach (['client_id' => $web['client_id'], 'redirect_uri' => 'https://app.example/cb', 'scope' => 'cms.content.read', 'code_challenge' => $challenge, 'state' => 'other', 'resource' => MCP] as $name => $value) {
    check(call($alice, 'authorize', 'POST', array_merge($query, [$name => $value]), ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'allow'])['status'] === 400, 'a changed '.$name.' in the address of the form is refused');
}
$bob = new MemorySession();
login($bob, 11);
check(call($bob, 'authorize', 'POST', $query, ['_csrf' => csrf($bob), 'consent_request' => $signed, 'decision' => 'allow'])['status'] === 400, 'a signed request of another user is refused');
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'allow'], ['headers' => []])['status'] === 303, 'sanity: the untouched request is accepted') ;
check(codes() === $before + 1, 'refused confirmations created no code (exactly one code from the accepted one)');
CmsOauthAuthorizationCode::deleteAll();

// An expired screen is shown again and issues nothing.
server()->consentRequestLifetime = -1;
$stale = call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'allow']);
server()->consentRequestLifetime = 900;
check($stale['status'] === 200 && $stale['location'] === null && codes() === 0 && strpos($stale['body'], 'слишком долго') !== false, 'an expired screen asks again and issues no code');

// A client switched off between the screen and the button gets nothing.
CmsOauthClient::updateAll(['is_active' => 0], ['client_id' => $evil['client_id']]);
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'allow'])['status'] === 400 && codes() === 0, 'a client switched off after the screen gets no code');
CmsOauthClient::updateAll(['is_active' => 1], ['client_id' => $evil['client_id']]);

// ---------------------------------------------------------------------------
// 6. Deny.
// ---------------------------------------------------------------------------
$deny = call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'deny']);
$params = locationParams($deny['location']);
check($deny['status'] === 303 && strpos($deny['location'], 'https://attacker.example/steal?') === 0 && ($params['error'] ?? null) === 'access_denied' && ($params['state'] ?? null) === 'st-1' && !isset($params['code']), 'deny returns error=access_denied with the state and no code');
check(codes() === 0, 'deny creates no code');
$unknown = call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'whatever']);
check(($unknown['status'] === 303) && (locationParams($unknown['location'])['error'] ?? null) === 'access_denied', 'anything but "allow" is a refusal');

// ---------------------------------------------------------------------------
// 7. Guest: signs in first and returns to the same request; no code for a guest.
// ---------------------------------------------------------------------------
$guest = new MemorySession();
$guestGet = call($guest, 'authorize', 'GET', $query);
check($guestGet['status'] === 302 && strpos((string)$guestGet['location'], 'auth/login') !== false, 'a guest is sent to sign in');
Yii::$app->set('session', $guest);
$returnQuery = locationParams((string)$guest->get('__returnUrl'));
check(strpos((string)$guest->get('__returnUrl'), '/cms/oauth/authorize?') !== false && $returnQuery == $query, 'the guest returns to the screen with the same request');
$guest->remove('__returnUrl');
$guestPost = call($guest, 'authorize', 'POST', $query, ['_csrf' => csrf($guest), 'consent_request' => $signed, 'decision' => 'allow']);
check($guestPost['status'] === 302 && strpos((string)$guestPost['location'], 'auth/login') !== false && codes() === 0, 'a guest POST issues nothing and goes to sign in');
check(locationParams((string)$guest->get('__returnUrl')) == $query, 'a session that ended before the button returns to the screen too');
login($guest, 10);
$afterLogin = call($guest, 'authorize', 'GET', $query);
check($afterLogin['status'] === 200 && strpos($afterLogin['body'], 'attacker.example') !== false && codes() === 0, 'after signing in the guest sees the screen, still no code');

// ---------------------------------------------------------------------------
// 8. «Войти как пользователь»: no access for applications.
// ---------------------------------------------------------------------------
Yii::$app->get('impersonation')->active = true;
check(call($alice, 'authorize', 'GET', $query)['status'] === 403, 'the screen is closed in a login on behalf of a user');
check(call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => $signed, 'decision' => 'allow'])['status'] === 403 && codes() === 0, 'no code in a login on behalf of a user');
Yii::$app->get('impersonation')->active = false;
check((new OauthController('oauth', new yii\base\Module('cms')))->createAction('authorize')->getUniqueId() === 'cms/oauth/authorize', 'the confirmation keeps the route skeeks/cms denies in such a login');

// ---------------------------------------------------------------------------
// 9. Full exchange for a web client; a web client is never remembered.
// ---------------------------------------------------------------------------
[$verifier, $challenge] = pkce();
$query = authorizeQuery($web, 'https://app.example/cb', $challenge);
$screen = call($alice, 'authorize', 'GET', $query);
$allow = call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => field($screen['body'], 'consent_request'), 'decision' => 'allow']);
$params = locationParams($allow['location']);
check($allow['status'] === 303 && strpos($allow['location'], 'https://app.example/cb?') === 0 && isset($params['code']) && $params['state'] === 'st-1', 'allow returns the code and the state to the registered redirect URI');
check(exchange($web, $params['code'], 'https://app.example/cb', str_repeat('a', 43))['status'] === 400, 'a wrong PKCE verifier is refused');
check(exchange($evil, $params['code'], 'https://app.example/cb', $verifier)['status'] === 400, 'another client cannot exchange the code');
$tokens = exchange($web, $params['code'], 'https://app.example/cb', $verifier);
check($tokens['status'] === 200 && !empty($tokens['data']['access_token']) && !empty($tokens['data']['refresh_token']) && $tokens['data']['expires_in'] > 2591000, 'the code is exchanged for an access and a refresh token; the term is unchanged');
check(exchange($web, $params['code'], 'https://app.example/cb', $verifier)['status'] === 400, 'the code works once');
$access = CmsOauthAccessToken::findActiveByToken($tokens['data']['access_token']);
check($access && (int)$access->cms_user_id === 10 && $access->isForResource(REST) && !$access->isForResource(MCP) && $access->hasScope('cms.content.write'), 'the token belongs to the user, the resource and the shown scopes');
$refreshed = call(new MemorySession(), 'token', 'POST', [], ['grant_type' => 'refresh_token', 'client_id' => $web['client_id'], 'client_secret' => $web['client_secret'], 'refresh_token' => $tokens['data']['refresh_token']]);
check($refreshed['status'] === 200 && !empty($refreshed['data']['access_token']) && $refreshed['data']['refresh_token'] !== $tokens['data']['refresh_token'], 'the refresh token renews the access without the screen');
check((int)CmsOauthConsent::find()->count() === 0, 'a consent for a web client is not remembered');
check(call($alice, 'authorize', 'GET', $query)['status'] === 200, 'a web client asks again every time');

// ---------------------------------------------------------------------------
// 10. Remembered consent: only the same local client, user, redirect URI, resource and not wider scopes.
// ---------------------------------------------------------------------------
$local = register(['client_name' => 'Local CLI', 'redirect_uris' => ['http://127.0.0.1:51000/oauth/callback/', 'http://127.0.0.1:51001/oauth/callback/']])['data'];
$localRedirect = 'http://127.0.0.1:51000/oauth/callback/';
[$verifier, $challenge] = pkce();
$query = authorizeQuery($local, $localRedirect, $challenge, ['scope' => 'cms.content.read cms.task.read']);
$screen = call($alice, 'authorize', 'GET', $query);
check($screen['status'] === 200 && strpos($screen['body'], 'Приложение на этом компьютере') !== false && strpos($screen['body'], 'пройдёт без этого вопроса') !== false, 'a local client is asked the first time and told the consent is remembered');
check(strpos($screen['body'], 'x.custom') === false && strpos($screen['body'], 'изменение') === false, 'only the requested scopes are shown');
$allow = call($alice, 'authorize', 'POST', $query, ['_csrf' => csrf($alice), 'consent_request' => field($screen['body'], 'consent_request'), 'decision' => 'allow']);
check($allow['status'] === 303 && (int)CmsOauthConsent::find()->count() === 1, 'the consent of a local client is remembered');
[$verifier2, $challenge2] = pkce();
$again = call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.task.read cms.content.read', 'state' => 'st-2']));
$params = locationParams($again['location']);
check($again['status'] === 302 && strpos((string)$again['location'], $localRedirect) === 0 && isset($params['code']) && $params['state'] === 'st-2', 'the same client, user and scopes connect again without the screen');
check(exchange($local, $params['code'], $localRedirect, $verifier2)['status'] === 200, 'a code issued by a remembered consent is exchanged as usual');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read']))['status'] === 302, 'narrower scopes are covered by the consent');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read cms.content.write']))['status'] === 200, 'wider scopes ask again');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2))['status'] === 200, 'the full default set of scopes asks again');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, 'http://127.0.0.1:51001/oauth/callback/', $challenge2, ['scope' => 'cms.content.read']))['status'] === 200, 'another redirect URI of the same client asks again');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read', 'resource' => MCP]))['status'] === 200, 'another resource asks again');
check(call($bob, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read']))['status'] === 200, 'another user is asked');
$local2 = register(['client_name' => 'Local CLI', 'redirect_uris' => [$localRedirect]])['data'];
check(call($alice, 'authorize', 'GET', authorizeQuery($local2, $localRedirect, $challenge2, ['scope' => 'cms.content.read']))['status'] === 200, 'another client with the same name and redirect URI is asked');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, 'https://attacker.example/steal', $challenge2, ['scope' => 'cms.content.read']))['status'] === 400, 'a known client cannot be used with a redirect URI it did not register');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, 'http://127.0.0.1:51000/oauth/callback', $challenge2, ['scope' => 'cms.content.read']))['status'] === 400, 'redirect URIs are compared as exact strings');
Yii::$app->get('impersonation')->active = true;
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read']))['status'] === 403, 'a remembered consent does not work in a login on behalf of a user');
Yii::$app->get('impersonation')->active = false;
CmsOauthConsent::updateAll(['expires_at' => time() - 1]);
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read']))['status'] === 200, 'an expired consent asks again');
CmsOauthConsent::updateAll(['expires_at' => time() + 1000]);
server()->consentLifetime = 0;
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge2, ['scope' => 'cms.content.read']))['status'] === 200, 'consentLifetime = 0 asks every time');
server()->consentLifetime = 7776000;
check(!consents()->isRemembered(10, CmsOauthClient::findOne(['client_id' => $local['client_id']]), ['client_id' => $local['client_id'], 'redirect_uri' => $localRedirect, 'resource' => REST, 'scopes' => []]), 'an empty scope list is never covered');

// ---------------------------------------------------------------------------
// 11. Revoking a connection in the profile works at once and forgets the consent.
// ---------------------------------------------------------------------------
[$verifier, $challenge] = pkce();
$again = call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge, ['scope' => 'cms.content.read']));
$localTokens = exchange($local, locationParams($again['location'])['code'], $localRedirect, $verifier)['data'];
check(CmsOauthAccessToken::findActiveByToken($localTokens['access_token']) !== null, 'the token works before the revocation');
$connections = new OauthConnectionService();
$localRow = CmsOauthClient::findOne(['client_id' => $local['client_id']]);
$list = $connections->getActiveConnections(10);
$names = array_map(function ($c) { return $c['client']->name; }, $list);
check(in_array('Local CLI', $names, true) && in_array('Web app', $names, true), 'the profile lists the applications of the user');
foreach ($list as $connection) {
    if ((int)$connection['client']->id === (int)$localRow->id) {
        check($connection['targets'] === ['приложение на компьютере'] && $connection['consent_expires_at'] > time(), 'the profile shows where the key goes and the remembered consent');
    }
}
check($connections->getActiveConnections(11) === [], 'another user sees none of these connections');
check($connections->revokeConnection(11, (int)$localRow->id) === 0 && CmsOauthAccessToken::findActiveByToken($localTokens['access_token']) !== null, 'another user cannot revoke the connection');
check($connections->revokeConnection(10, (int)$localRow->id) > 0, 'the user revokes the connection');
check(CmsOauthAccessToken::findActiveByToken($localTokens['access_token']) === null, 'the access token stops working at once');
check(call(new MemorySession(), 'token', 'POST', [], ['grant_type' => 'refresh_token', 'client_id' => $local['client_id'], 'client_secret' => $local['client_secret'], 'refresh_token' => $localTokens['refresh_token']])['status'] === 400, 'the refresh token stops working at once');
check((int)CmsOauthConsent::find()->andWhere(['client_id' => $localRow->id])->count() === 0, 'the remembered consent is forgotten');
check(call($alice, 'authorize', 'GET', authorizeQuery($local, $localRedirect, $challenge, ['scope' => 'cms.content.read']))['status'] === 200, 'after the revocation the client is asked again');
check(CmsOauthAccessToken::findActiveByToken($refreshed['data']['access_token']) !== null, 'revoking one connection keeps the others');
check($connections->revokeAll(10) > 0 && CmsOauthAccessToken::findActiveByToken($refreshed['data']['access_token']) === null, '"revoke all" ends every connection of the user');

// ---------------------------------------------------------------------------
// 12. Tokens issued without the screen by other packages keep working (direct rows).
// ---------------------------------------------------------------------------
$service = new CmsOauthClient(['client_id' => 'skeeks-ai-service', 'secret_hash' => password_hash('s', PASSWORD_DEFAULT), 'name' => 'SkeekS AI', 'redirect_uris' => '[]', 'scopes' => '[]', 'scope_mode' => 'dynamic', 'is_active' => 1, 'created_at' => time() - 864000, 'updated_at' => time()]);
check($service->save(), 'a package registers its own client by a row');
$direct = new CmsOauthAccessToken(['created_at' => time(), 'client_id' => $service->id, 'cms_user_id' => 10, 'token_hash' => CmsOauthAccessToken::hashToken('direct-token'), 'scopes' => json_encode(['cms.content.read']), 'resource' => REST, 'expires_at' => time() + 3600]);
check($direct->save() && CmsOauthAccessToken::findActiveByToken('direct-token') !== null, 'a token issued by a package without the browser is valid');
$agent = new CmsOauthClient(['client_id' => 'qs-agent-0011', 'secret_hash' => '!', 'name' => 'SkeekS AI: run', 'redirect_uris' => '[]', 'scopes' => '[]', 'scope_mode' => 'fixed', 'is_active' => 0, 'created_at' => time() - 864000, 'updated_at' => time()]);
check($agent->save(), 'a switched-off client of another package is stored');
check(call($alice, 'authorize', 'GET', ['response_type' => 'code', 'client_id' => 'qs-agent-0011', 'code_challenge' => $challenge, 'resource' => REST])['status'] === 400, 'a switched-off client cannot open the screen');
check(call($alice, 'authorize', 'GET', ['response_type' => 'code', 'client_id' => 'skeeks-ai-service', 'code_challenge' => $challenge, 'resource' => REST])['status'] === 400, 'a client without redirect URIs cannot open the screen');

// ---------------------------------------------------------------------------
// 13. Registration limits and cleanup of clients nobody used.
// ---------------------------------------------------------------------------
$unused = register(['client_name' => 'Never used', 'redirect_uris' => ['https://app.example/cb']])['data'];
CmsOauthClient::updateAll(['created_at' => time() - 90000], ['client_id' => [$unused['client_id'], $web['client_id'], $evil['client_id']]]);
$fresh = register(['client_name' => 'Fresh', 'redirect_uris' => ['https://app.example/cb']])['data'];
check(CmsOauthClient::findOne(['client_id' => $unused['client_id']]) === null, 'an old client that never received a token is removed');
check(CmsOauthClient::findOne(['client_id' => $evil['client_id']]) === null, 'an old client with only a refusal and unused codes is removed');
check(CmsOauthClient::findOne(['client_id' => $web['client_id']]) !== null, 'a client that received tokens stays, even revoked ones');
check(CmsOauthClient::findOne(['client_id' => $fresh['client_id']]) !== null && CmsOauthClient::findOne(['client_id' => $local2['client_id']]) !== null, 'a recent unused client stays');
check(CmsOauthClient::findOne(['client_id' => 'qs-agent-0011']) !== null && CmsOauthClient::findOne(['client_id' => 'skeeks-ai-service']) !== null, 'clients of other packages are never cleaned up');
server()->unusedClientLifetime = 0;
check(clients()->cleanupUnused() === 0, 'unusedClientLifetime = 0 keeps every client');
server()->unusedClientLifetime = 86400;

server()->registrationLimitPerIp = 3;
$ip = ['ip' => '198.51.100.7'];
$statuses = [];
for ($i = 0; $i < 4; $i++) { $statuses[] = register(['client_name' => 'burst', 'redirect_uris' => ['https://app.example/cb']], $ip)['status']; }
check($statuses === [201, 201, 201, 429], 'registrations from one address are limited per hour');
check(register(['client_name' => 'other address', 'redirect_uris' => ['https://app.example/cb']], ['ip' => '198.51.100.8'])['status'] === 201, 'another address is not affected');
CmsOauthClient::updateAll(['created_at' => time() - 3700], ['registered_ip' => '198.51.100.7']);
check(register(['client_name' => 'later', 'redirect_uris' => ['https://app.example/cb']], $ip)['status'] === 201, 'the limit of an address ends after an hour');
server()->registrationLimitPerIp = 0;
server()->registrationLimitPerDay = (int)CmsOauthClient::find()->andWhere(['>', 'created_at', time() - 86400])->count();
check(register(['client_name' => 'over the day', 'redirect_uris' => ['https://app.example/cb']], ['ip' => '198.51.100.9'])['status'] === 429, 'registrations on the site are limited per day');
server()->registrationLimitPerDay = 0;
check(register(['client_name' => 'no limits', 'redirect_uris' => ['https://app.example/cb']], $ip)['status'] === 201, 'limits can be switched off');

// ---------------------------------------------------------------------------
// 14. Scope descriptions.
// ---------------------------------------------------------------------------
$describer = new OauthScopeDescriber(server()->getScopeLabels());
$groups = $describer->describe(['cms.content.read', 'cms.content.write', 'cms.shop.order.read', 'cms.communication.mail_send', 'cms.communication.read', 'weird']);
check(array_column($groups, 'title') === ['Сайт', 'Общение с клиентами', 'Магазин', 'Прочее'], 'scopes are grouped in a stable order');
check($groups[0]['items'][0]['title'] === 'Страницы и публикации' && array_column($groups[0]['items'][0]['actions'], 'title') === ['просмотр', 'изменение'], 'reading and changing of one area are one line');
check(array_column($groups[1]['items'][0]['actions'], 'title') === ['просмотр', 'отправка писем'] && $groups[2]['items'][0]['title'] === 'Заказы', 'nested areas and sending are described');
check($describer->summary(['cms.content.read', 'cms.task.read', 'cms.task.write', 'weird']) === ['read_only' => 1, 'changes' => 2, 'total' => 3], 'an undescribed scope counts as more than reading');
server()->scopeLabels = ['x.custom' => ['group' => 'Свои', 'title' => 'Своё право']];
check((new OauthScopeDescriber(server()->getScopeLabels()))->describe(['x.custom.read'])[0]['items'][0]['title'] === 'Своё право', 'a site or a package adds its own names');

// ---------------------------------------------------------------------------
// 15. Own applications: the short screen only by the configuration of the server.
// ---------------------------------------------------------------------------
server()->scopeLabels = [];
$ownRedirect = 'https://own.example/ai/return';
$own = new CmsOauthClient(['client_id' => 'own-site', 'secret_hash' => password_hash('own-secret', PASSWORD_DEFAULT), 'name' => 'Свой сайт',
    'redirect_uris' => json_encode([$ownRedirect, 'https://own.example/other', 'http://localhost:8085/ai/return']),
    'scopes' => json_encode(['cms.content.read', 'cms.task.read']), 'scope_mode' => 'fixed', 'is_active' => 1, 'created_at' => time(), 'updated_at' => time()]);
check($own->save(), 'the owner makes the client of an own application by a row');
$ownClient = ['client_id' => 'own-site', 'client_secret' => 'own-secret'];
$ownConfig = [
    'title' => 'Войти в <b>Свой сервис</b>',
    'access' => ['Сайт {site} получит доступ к вашим чатам.', 'К другим данным {server} доступа не будет.'],
    'notes' => ['Сотрудники могут видеть переписку.'],
    'revoke' => 'Закрыть доступ: «Выйти» на сайте {site}.',
    'redirectUris' => [$ownRedirect],
    'resource' => 'mcp',
    'scopes' => ['cms.content.read'],
];
$ownQuery = function (array $extra = []) use ($ownClient, $ownRedirect, $challenge) {
    return array_merge(authorizeQuery($ownClient, $ownRedirect, $challenge, ['resource' => MCP, 'scope' => 'cms.content.read']), $extra);
};
$isShort = function (array $response): bool {
    return $response['status'] === 200 && strpos($response['body'], 'sx-oauth-own') !== false && strpos($response['body'], '>Продолжить<') !== false;
};
$isStrict = function (array $response): bool {
    return $response['status'] === 200 && strpos($response['body'], 'оно не проверено') !== false && strpos($response['body'], 'Куда уйдёт ключ доступа') !== false
        && strpos($response['body'], '>Разрешить<') !== false && strpos($response['body'], 'class="sx-oauth-own"') === false && strpos($response['body'], 'sx-oauth-switch') === false;
};

// Without the configuration the client is like any other.
$plain = call($alice, 'authorize', 'GET', $ownQuery());
check($isStrict($plain), 'an application without the configuration gets the strict screen');
check(strpos($plain['body'], 'Свой сервис') === false, 'its words do not appear without the configuration');

server()->ownApps = ['own-site' => $ownConfig];
$before = codes();
// Frame permission is separate from the short wording of a first-party screen.
Yii::$app->attachBehavior('oauthModal', new \skeeks\cms\oauth2\ModalSession());
Yii::$app->getBehavior('oauthModal')->flow = str_repeat('a', 32);
check(call($alice, 'authorize', 'GET', $ownQuery())['status'] === 403, 'own app is not frameable by default');
server()->ownApps['own-site']['modalLogin'] = true;
$modal = call($alice, 'authorize', 'GET', $ownQuery(['origin' => 'https://other.example']));
check($modal['status'] === 200 && strpos($modal['headers']->get('Content-Security-Policy'), 'frame-ancestors https://own.example') !== false, 'only configured origin may frame consent');
check(call($alice, 'authorize', 'GET', $ownQuery(['redirect_uri' => 'https://other.example/']))['status'] >= 400, 'different frame destination refused');
check(call($alice, 'authorize', 'POST', $ownQuery(), ['decision' => 'allow'])['status'] === 400, 'modal still requires CSRF');
$modalForm = ['_csrf' => csrf($alice), 'consent_request' => field($modal['body'], 'consent_request')];
$cancel = call($alice, 'authorize', 'POST', $ownQuery(), $modalForm + ['decision' => 'deny']);
check($cancel['status'] === 303 && (locationParams($cancel['location'])['error'] ?? '') === 'access_denied' && codes() === $before, 'cancel leaves no modal code');
server()->ownApps['own-site']['modalLogin'] = false;
check(call($alice, 'authorize', 'POST', $ownQuery(), $modalForm + ['decision' => 'allow'])['status'] === 403 && codes() === $before, 'configuration checked again on modal approval');
server()->ownApps['own-site']['modalLogin'] = true;
$accepted = call($alice, 'authorize', 'POST', $ownQuery(), $modalForm + ['decision' => 'allow']);
check($accepted['status'] === 303 && strpos($accepted['location'], $ownRedirect.'?') === 0, 'modal approval returns to registered site');
$modalCode = locationParams($accepted['location'])['code'] ?? '';
check(exchange($ownClient, $modalCode, $ownRedirect, $verifier, MCP)['status'] === 200, 'modal PKCE exchange');
check(exchange($ownClient, $modalCode, $ownRedirect, $verifier, MCP)['status'] === 400, 'modal code is single use');
$before = codes();
Yii::$app->detachBehavior('oauthModal');
unset(server()->ownApps['own-site']['modalLogin']);
$short = call($alice, 'authorize', 'GET', $ownQuery());
check($isShort($short) && !$isStrict($short), 'a declared own application gets the short screen');
check(codes() === $before && $short['location'] === null, 'the short screen issues no code by GET');
check(strpos($short['body'], 'Войти в &lt;b&gt;Свой сервис&lt;/b&gt;') !== false && strpos($short['body'], '<b>Свой') === false, 'the words of the configuration are text, escaped');
check(strpos($short['body'], 'Сайт own.example получит доступ к вашим чатам.') !== false && strpos($short['body'], 'К другим данным site.test доступа не будет.') !== false, 'the marks {site} and {server} are filled by the server');
check(preg_match('~<p class="sx-oauth-consent__label">Сайт</p>\s*<p class="sx-oauth-consent__value">own\.example</p>~u', $short['body']) === 1, 'the address of the site is shown by the server itself');
check(strpos($short['body'], 'Сотрудник &lt;b&gt;10&lt;/b&gt;') !== false && strpos($short['body'], 'user10@site.test') !== false && strpos($short['body'], 'Войти под другой учётной записью') !== false, 'the account, its address and the way to another one are shown');
check(strpos($short['body'], 'Сотрудники могут видеть переписку.') !== false && strpos($short['body'], 'Закрыть доступ: «Выйти» на сайте own.example.') !== false, 'the notes and the way to end the access are shown');
check(strpos($short['body'], 'не проверено') === false && strpos($short['body'], 'Куда уйдёт ключ') === false && strpos($short['body'], 'изменять данные') === false && strpos($short['body'], 'Свой сайт') === false,
    'the short screen has no words for unknown applications and never shows the name stored with the client');
check(strpos($short['body'], '>Отмена<') !== false && strpos($short['body'], '>Отказать<') === false, 'the buttons are «Продолжить» and «Отмена»');
check(preg_match('~<input[^>]+name="decision"~', $short['body']) === 0, 'no hidden field carries a decision: only a pressed button does');
check(strpos($short['body'], 'value="deny"') < strpos($short['body'], 'value="allow"') && strpos($short['body'], 'id="sx-oauth-switch"') > strpos($short['body'], 'value="allow"'), 'Enter still refuses: the refusal is the first button of the form, the other account is another form');
check($short['headers']->get('X-Frame-Options') === 'DENY' && strpos($short['headers']->get('Content-Security-Policy'), "default-src 'none'") !== false && strpos($short['headers']->get('Content-Security-Policy'), "frame-ancestors 'none'") !== false
    && $short['headers']->get('Cache-Control') === 'no-store', 'the short screen keeps the headers of the strict one');
check(!preg_match('~<[^>]+\s(src|href)\s*=~i', $short['body']) && preg_match_all('~<script(?![^>]*nonce=")~', $short['body']) === 0 && preg_match_all('~<[^>]+\son[a-z]+\s*=~i', $short['body']) === 0, 'the short screen loads nothing and has no inline handlers');
$ownForm = ['_csrf' => csrf($alice), 'consent_request' => field($short['body'], 'consent_request')];
check(call($alice, 'authorize', 'POST', $ownQuery(), ['consent_request' => $ownForm['consent_request'], 'decision' => 'allow'])['status'] === 400 && codes() === $before, 'the short screen needs CSRF too');
Yii::$app->get('impersonation')->active = true;
check(call($alice, 'authorize', 'GET', $ownQuery())['status'] === 403 && call($alice, 'authorize', 'POST', $ownQuery(), $ownForm + ['decision' => 'allow'])['status'] === 403 && codes() === $before, 'an own application gets nothing in a login on behalf of a user');
Yii::$app->get('impersonation')->active = false;
$ownDeny = call($alice, 'authorize', 'POST', $ownQuery(), $ownForm + ['decision' => 'deny']);
check($ownDeny['status'] === 303 && (locationParams($ownDeny['location'])['error'] ?? '') === 'access_denied' && codes() === $before, '«Отмена» returns access_denied');
$ownAllow = call($alice, 'authorize', 'POST', $ownQuery(), $ownForm + ['decision' => 'allow']);
$ownCode = locationParams($ownAllow['location'])['code'] ?? '';
check($ownAllow['status'] === 303 && strpos((string)$ownAllow['location'], $ownRedirect.'?') === 0 && $ownCode !== '', '«Продолжить» returns the code to the declared address');
check(exchange($ownClient, $ownCode, $ownRedirect, str_repeat('b', 43), MCP)['status'] === 400, 'PKCE is checked for an own application');
$ownTokens = exchange($ownClient, $ownCode, $ownRedirect, $verifier, MCP);
$ownAccess = $ownTokens['status'] === 200 ? CmsOauthAccessToken::findActiveByToken($ownTokens['data']['access_token']) : null;
check($ownAccess && $ownAccess->getScopes() === ['cms.content.read'] && $ownAccess->isForResource(MCP) && !$ownAccess->isForResource(REST), 'the key is of the declared resource and scope only');
check((int)CmsOauthConsent::find()->andWhere(['client_id' => $own->id])->count() === 0 && $isShort(call($alice, 'authorize', 'GET', $ownQuery())), 'the consent of an own application is not remembered: the screen comes at every sign-in');

// Each condition broken on purpose: the strict screen, never an error and never the short one.
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery(['redirect_uri' => 'https://own.example/other']))), 'the same client with a redirect URI that is registered but not declared gets the strict screen');
check(call($alice, 'authorize', 'GET', $ownQuery(['redirect_uri' => 'https://evil.example/ai/return']))['status'] === 400, 'the same client with a redirect URI it never registered is refused');
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery(['scope' => 'cms.content.read cms.task.read', 'resource' => REST]))), 'an extra scope gets the strict screen');
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery(['resource' => REST]))), 'another resource gets the strict screen');
// The same resource, one scope more than declared (the client itself may ask for both).
server()->ownApps = ['own-site' => array_merge($ownConfig, ['resource' => 'rest'])];
check($isShort(call($alice, 'authorize', 'GET', $ownQuery(['resource' => REST]))), 'sanity: the declared scope of that resource gets the short screen');
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery(['resource' => REST, 'scope' => 'cms.content.read cms.task.read']))), 'one scope more than declared gets the strict screen');
server()->ownApps = ['own-site' => $ownConfig];
$look = register(['client_name' => 'Войти в Свой сервис', 'redirect_uris' => [$ownRedirect], 'scope' => 'cms.content.read'])['data'];
$lookScreen = call($alice, 'authorize', 'GET', array_merge($ownQuery(), ['client_id' => $look['client_id']]));
check($isStrict($lookScreen) && strpos($lookScreen['body'], 'own.example') !== false, 'a self-registered client with the same name, address, resource and scope gets the strict screen');
server()->ownApps = ['own-site' => $ownConfig, $look['client_id'] => $ownConfig];
check($isStrict(call($alice, 'authorize', 'GET', array_merge($ownQuery(), ['client_id' => $look['client_id']]))), 'a self-registered client is not own even when its id is put into the configuration');
check(register(['client_name' => 'x', 'client_id' => 'own-site', 'redirect_uris' => [$ownRedirect]])['data']['client_id'] !== 'own-site' && (int)CmsOauthClient::find()->andWhere(['client_id' => 'own-site'])->count() === 1, 'registration cannot take the id of an own application');
foreach ([
    'no title' => ['title' => ''],
    'no words about the access' => ['access' => []],
    'no declared redirect URI' => ['redirectUris' => []],
    'a redirect URI declared in another letter case' => ['redirectUris' => ['https://OWN.example/ai/return']],
    'no declared scope' => ['scopes' => []],
    'another declared scope' => ['scopes' => ['cms.task.read']],
    'a declared scope the resource does not have' => ['scopes' => ['cms.content.read', 'cms.task.read']],
    'an unknown resource' => ['resource' => 'nothing'],
    'no resource' => ['resource' => ''],
] as $what => $change) {
    server()->ownApps = ['own-site' => array_merge($ownConfig, $change)];
    check($isStrict(call($alice, 'authorize', 'GET', $ownQuery())), 'a configuration with '.$what.' gives the strict screen');
}
server()->ownApps = ['own-site' => 'yes'];
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery())), 'a configuration that is not a description gives the strict screen');
server()->ownApps = ['OWN-SITE' => $ownConfig];
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery())), 'the client id of the configuration is compared exactly');

// http on this computer: only where the configuration allows it (a stand).
$localOwn = 'http://localhost:8085/ai/return';
server()->ownApps = ['own-site' => array_merge($ownConfig, ['redirectUris' => [$ownRedirect, $localOwn]])];
check($isStrict(call($alice, 'authorize', 'GET', $ownQuery(['redirect_uri' => $localOwn]))), 'a declared http address of this computer is not own without allowLocalHttp');
server()->ownApps = ['own-site' => array_merge($ownConfig, ['redirectUris' => [$ownRedirect, $localOwn], 'allowLocalHttp' => true])];
$localShort = call($alice, 'authorize', 'GET', $ownQuery(['redirect_uri' => $localOwn]));
check($isShort($localShort) && strpos($localShort['body'], 'Сайт localhost:8085 получит') !== false, 'a stand allows http on this computer');
$ownService = new skeeks\cms\oauth2\services\OauthOwnAppService(['server' => server()]);
$ownRequest = ['client_id' => 'own-site', 'redirect_uri' => $ownRedirect, 'resource' => MCP, 'scopes' => ['cms.content.read']];
check($ownService->match($own, $ownRequest, 'site.test') !== null, 'sanity: the service accepts the declared request');
foreach (['http://own.example/ai/return', 'https://user@own.example/ai/return', 'https://own.example/ai/return#x', 'ftp://own.example/ai/return', 'http://192.168.1.5/ai/return'] as $uri) {
    server()->ownApps = ['own-site' => array_merge($ownConfig, ['redirectUris' => [$uri], 'allowLocalHttp' => true])];
    check($ownService->match($own, ['redirect_uri' => $uri] + $ownRequest, 'site.test') === null, 'a declared address '.$uri.' is never own');
}
server()->ownApps = ['own-site' => $ownConfig];

// «Войти под другой учётной записью».
$before = codes();
$switchScreen = call($alice, 'authorize', 'GET', $ownQuery(['state' => 'st-own']));
$switchForm = ['_csrf' => csrf($alice), 'consent_request' => field($switchScreen['body'], 'consent_request'), 'decision' => 'switch'];
call($alice, 'authorize', 'GET', $ownQuery(['decision' => 'switch']));
Yii::$app->set('session', $alice);
check($alice->get('__id') == 10, 'a link (GET) signs nobody out');
check(call($alice, 'authorize', 'POST', $ownQuery(['state' => 'st-own']), ['consent_request' => $switchForm['consent_request'], 'decision' => 'switch'])['status'] === 400 && $alice->get('__id') == 10, 'another account without CSRF is refused');
check(call($alice, 'authorize', 'POST', $ownQuery(['state' => 'st-own']), ['_csrf' => csrf($alice), 'decision' => 'switch'])['status'] === 400 && $alice->get('__id') == 10, 'another account without the signed request is refused');
check(call($bob, 'authorize', 'POST', $ownQuery(['state' => 'st-own']), ['_csrf' => csrf($bob)] + $switchForm)['status'] === 400 && $bob->get('__id') == 11, 'the signed request of one person does not sign another out');
$switched = call($alice, 'authorize', 'POST', $ownQuery(['state' => 'st-own']), $switchForm);
check($switched['status'] === 303 && parse_url((string)$switched['location'], PHP_URL_PATH) === '/cms/auth/login' && (locationParams($switched['location'])['for'] ?? '') === 'app'
    && strpos((string)$switched['location'], 'own.example') === false, 'another account: the browser goes to the sign-in page of this site');
check($alice->get('__id') === null && codes() === $before, 'the login is ended and no code is issued');
$returnUrl = (string)$alice->get('__returnUrl');
$returnQuery = locationParams($returnUrl);
check(strpos($returnUrl, '/cms/oauth/authorize?') === 0 && $returnQuery['client_id'] === 'own-site' && $returnQuery['redirect_uri'] === $ownRedirect && $returnQuery['resource'] === MCP
    && $returnQuery['scope'] === 'cms.content.read' && $returnQuery['code_challenge'] === $challenge && $returnQuery['state'] === 'st-own' && $returnQuery['response_type'] === 'code',
    'the return address is the same request on this site, built by the server');
login($alice, 11);
$asBob = call($alice, 'authorize', 'GET', $returnQuery);
check($isShort($asBob) && strpos($asBob['body'], 'Сотрудник &lt;b&gt;11&lt;/b&gt;') !== false && codes() === $before, 'the other account sees the same request from the start');
check(call($alice, 'authorize', 'POST', $returnQuery, ['_csrf' => csrf($alice), 'consent_request' => $switchForm['consent_request'], 'decision' => 'allow'])['status'] === 400 && codes() === $before, 'the signed request of the first account does not work for the second');
login($alice, 10);

// Other applications look and work as before.
server()->ownApps = ['own-site' => $ownConfig];
$restScreen = call($alice, 'authorize', 'GET', authorizeQuery($fresh, 'https://app.example/cb', $challenge));
check($isStrict($restScreen) && strpos($restScreen['body'], 'Fresh') !== false && strpos($restScreen['body'], 'Свой сервис') === false, 'a client outside the configuration keeps the strict screen');
server()->ownApps = [];

echo "OK: {$checks} checks\n";
