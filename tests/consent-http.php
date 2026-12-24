<?php
/**
 * Consent screen over HTTP against a running stand: the real site with its
 * sessions, CSRF cookies, REST and MCP endpoints (skeeks/cms-mcp).
 *
 *   php tests/consent-http.php <base url> <sign-in url of user A> <sign-in url of user B> [<host:port:connect-host:connect-port>] [<profile path>]
 *
 * The sign-in URLs are the stand's own passwordless local login (a project
 * endpoint that exists only on a stand); user A must open the administration
 * profile. Example for the skeeks.com stand, run inside its php container:
 *
 *   php tests/consent-http.php http://localhost:8080 '/site?id=1' '/site?id=5' localhost:8080:nginx:80
 *
 * Never run it against production: it registers clients and issues tokens
 * (all of them are revoked at the end).
 */
if ($argc < 4) {
    fwrite(STDERR, "usage: php consent-http.php <base url> <sign-in url A> <sign-in url B> [connect-to] [profile path]\n");
    exit(2);
}
$base = rtrim($argv[1], '/');
$loginA = $argv[2];
$loginB = $argv[3];
$connectTo = $argv[4] ?? '';
$profile = rtrim($argv[5] ?? '/~sxx/cms/admin-profile', '/');
$host = parse_url($base, PHP_URL_HOST);
if (!in_array($host, ['localhost', '127.0.0.1'], true) && !preg_match('~\.(test|localhost)$~', (string)$host)) {
    fwrite(STDERR, "Refusing to run against {$host}: only a local stand.\n");
    exit(2);
}

$checks = 0;
function check($ok, string $message) { global $checks; ++$checks; if (!$ok) { throw new RuntimeException('FAILED #'.$checks.': '.$message); } }

final class Browser
{
    private $jar;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'oauth-consent-'); }
    public function __destruct() { @unlink($this->jar); }

    public function request(string $method, string $url, $body = null, array $headers = []): array
    {
        global $base, $connectTo;
        $curl = curl_init(strpos($url, 'http') === 0 ? $url : $base.$url);
        $headers = array_merge(['Accept: text/html'], $headers);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
        if ($connectTo !== '') { curl_setopt($curl, CURLOPT_CONNECT_TO, [$connectTo]); }
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body); }
        $raw = curl_exec($curl);
        if ($raw === false) { throw new RuntimeException('HTTP error: '.curl_error($curl)); }
        $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $result = ['status' => $status, 'body' => substr($raw, $size), 'headers' => []];
        foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
            if (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $result['headers'][strtolower(trim($name))] = trim($value);
            }
        }
        $result['location'] = $result['headers']['location'] ?? null;
        $result['json'] = json_decode($result['body'], true);
        return $result;
    }
    public function get(string $url, array $headers = []): array { return $this->request('GET', $url, null, $headers); }
    public function post(string $url, $body, array $headers = []): array { return $this->request('POST', $url, $body, $headers); }
}
function api(): Browser { return new Browser(); }
function pkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}
function fields(string $html): array
{
    preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $html, $matches, PREG_SET_ORDER);
    $result = [];
    foreach ($matches as $match) { $result[$match[1]] = html_entity_decode($match[2], ENT_QUOTES); }
    return $result;
}
function query(?string $url): array { parse_str((string)parse_url((string)$url, PHP_URL_QUERY), $params); return $params; }
function register(string $name, array $redirectUris): array
{
    $response = api()->post('/cms/oauth/register', json_encode(['client_name' => $name, 'redirect_uris' => $redirectUris]), ['Content-Type: application/json', 'Accept: application/json']);
    check($response['status'] === 201 && !empty($response['json']['client_id']), 'client registration: '.$response['status']);
    return $response['json'];
}
function authorizeUrl(array $client, string $redirect, string $challenge, string $resource, array $extra = []): string
{
    return '/cms/oauth/authorize?'.http_build_query(array_merge(['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => $redirect,
        'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => $resource, 'state' => 'state-1'], $extra));
}
function token(array $client, array $params): array
{
    return api()->post('/cms/oauth/token', array_merge(['client_id' => $client['client_id'], 'client_secret' => $client['client_secret']], $params), ['Accept: application/json']);
}
function rest(string $accessToken): array { return api()->get('/cms/rest-api/context', ['Authorization: Bearer '.$accessToken, 'Accept: application/json']); }
function mcp(string $accessToken): array
{
    return api()->post('/cms/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'consent-http', 'version' => '1']]]),
        ['Authorization: Bearer '.$accessToken, 'Content-Type: application/json', 'Accept: application/json, text/event-stream']);
}
/** Passes the screen: GET, then the button. Returns the response of the button. */
function decide(Browser $browser, string $url, string $decision): array
{
    $screen = $browser->get($url);
    check($screen['status'] === 200, 'the screen opens before "'.$decision.'": '.$screen['status']);
    return $browser->post($url, array_merge(fields($screen['body']), ['decision' => $decision]));
}

$suffix = bin2hex(random_bytes(4));
$restUri = $base.'/cms/rest-api';
$mcpUri = $base.'/cms/mcp';

// 1. Metadata an MCP client starts from.
$resourceMeta = api()->get('/.well-known/oauth-protected-resource/cms/rest-api', ['Accept: application/json'])['json'];
check(($resourceMeta['resource'] ?? null) === $restUri && count($resourceMeta['authorization_servers']) === 1, 'protected-resource metadata of the REST API');
$serverMeta = api()->get('/.well-known/oauth-authorization-server/cms/oauth', ['Accept: application/json'])['json'];
check(($serverMeta['authorization_endpoint'] ?? null) === $base.'/cms/oauth/authorize' && in_array('S256', $serverMeta['code_challenge_methods_supported'], true), 'authorization-server metadata');
$unauthorized = api()->get('/cms/rest-api/context', ['Accept: application/json']);
check($unauthorized['status'] === 401 && strpos($unauthorized['headers']['www-authenticate'] ?? '', 'resource_metadata=') !== false, 'REST without a token answers 401 with the metadata pointer');

// 2. The attack: a client of the link's author, a signed-in victim, one GET.
$evil = register('Claude '.$suffix, ['https://attacker.example.test/steal']);
[$evilVerifier, $evilChallenge] = pkce();
$evilUrl = authorizeUrl($evil, 'https://attacker.example.test/steal', $evilChallenge, $restUri);

$guest = new Browser();
$guestGet = $guest->get($evilUrl);
check($guestGet['status'] === 302 && strpos((string)$guestGet['location'], 'attacker.example.test') === false, 'a guest is sent to sign in, not to the client');
check(strpos((string)$guestGet['location'], 'for=app') !== false, 'the sign-in page is told that it is for an application: it keeps the way back');

$alice = new Browser();
check(in_array($alice->get($loginA)['status'], [200, 302], true), 'user A signs in');
$screen = $alice->get($evilUrl);
check($screen['status'] === 200 && $screen['location'] === null, 'one GET of the signed-in victim gives no redirect and no code');
check(strpos($screen['body'], 'attacker.example.test') !== false && strpos($screen['body'], 'Claude '.$suffix) !== false && strpos($screen['body'], 'не проверено') !== false, 'the screen shows where the key would go and the unverified name');
check(($screen['headers']['x-frame-options'] ?? '') === 'DENY' && strpos($screen['headers']['content-security-policy'] ?? '', "frame-ancestors 'none'") !== false, 'the screen cannot be framed');
check(strpos($screen['headers']['cache-control'] ?? '', 'no-store') !== false, 'the screen is not cached');
check(strpos($screen['headers']['content-security-policy'] ?? '', "default-src 'none'") !== false && !preg_match('~<[^>]+\s(src|href)\s*=~i', $screen['body']), 'the screen loads nothing from outside');
$form = fields($screen['body']);
check(isset($form['consent_request']) && count($form) === 2, 'the form carries the CSRF token and the signed request');
$csrfName = array_values(array_diff(array_keys($form), ['consent_request']))[0];

// 3. Confirmation only by POST with CSRF and the untouched request.
check($alice->post($evilUrl, ['consent_request' => $form['consent_request'], 'decision' => 'allow'])['status'] === 400, 'POST without CSRF is refused');
[$payload, $mac] = explode('.', $form['consent_request']);
$data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
$data['req']['scopes'] = array_slice($data['req']['scopes'], 0, 1);
$forged = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=').'.'.$mac;
check($alice->post($evilUrl, array_merge($form, ['consent_request' => $forged, 'decision' => 'allow']))['status'] === 400, 'a changed signed request is refused');
$other = register('Other '.$suffix, ['https://other.example.test/cb']);
check($alice->post(authorizeUrl($other, 'https://other.example.test/cb', $evilChallenge, $restUri), array_merge($form, ['decision' => 'allow']))['status'] === 400, 'the request of one screen cannot confirm another address');
$bob = new Browser();
check(in_array($bob->get($loginB)['status'], [200, 302], true), 'user B signs in');
$bobScreen = $bob->get($evilUrl);
check($bob->post($evilUrl, array_merge(fields($bobScreen['body']), ['consent_request' => $form['consent_request'], 'decision' => 'allow']))['status'] === 400, 'a signed request of another user is refused');

// 4. Deny.
$deny = $alice->post($evilUrl, array_merge($form, ['decision' => 'deny']));
$denied = query($deny['location']);
check($deny['status'] === 303 && strpos((string)$deny['location'], 'https://attacker.example.test/steal?') === 0 && ($denied['error'] ?? '') === 'access_denied' && ($denied['state'] ?? '') === 'state-1' && !isset($denied['code']), 'deny returns error=access_denied and the state');

// 5. Full exchange of a web client: REST.
$web = register('Web client '.$suffix, ['https://client.example.test/cb']);
[$verifier, $challenge] = pkce();
$allow = decide($alice, authorizeUrl($web, 'https://client.example.test/cb', $challenge, $restUri), 'allow');
$allowed = query($allow['location']);
check($allow['status'] === 303 && strpos((string)$allow['location'], 'https://client.example.test/cb?') === 0 && !empty($allowed['code']) && $allowed['state'] === 'state-1', 'allow returns the code and the state');
check(token($evil, ['grant_type' => 'authorization_code', 'code' => $allowed['code'], 'redirect_uri' => 'https://client.example.test/cb', 'code_verifier' => $verifier])['status'] === 400, 'another client cannot exchange the code');
$tokens = token($web, ['grant_type' => 'authorization_code', 'code' => $allowed['code'], 'redirect_uri' => 'https://client.example.test/cb', 'code_verifier' => $verifier, 'resource' => $restUri]);
check($tokens['status'] === 200 && !empty($tokens['json']['access_token']) && !empty($tokens['json']['refresh_token']), 'the code is exchanged for tokens');
$tokens = $tokens['json'];
check(rest($tokens['access_token'])['status'] === 200, 'REST accepts the token');
check(api()->get('/cms/rest-api/tools/index', ['Authorization: Bearer '.$tokens['access_token'], 'Accept: application/json'])['status'] === 200, 'the REST tool catalog opens');
check(in_array(mcp($tokens['access_token'])['status'], [401, 403], true), 'MCP refuses a token issued for REST');

// 6. Full exchange for MCP.
[$mcpVerifier, $mcpChallenge] = pkce();
$mcpAllow = decide($alice, authorizeUrl($web, 'https://client.example.test/cb', $mcpChallenge, $mcpUri), 'allow');
$mcpTokens = token($web, ['grant_type' => 'authorization_code', 'code' => query($mcpAllow['location'])['code'] ?? '', 'redirect_uri' => 'https://client.example.test/cb', 'code_verifier' => $mcpVerifier, 'resource' => $mcpUri]);
check($mcpTokens['status'] === 200, 'the MCP code is exchanged');
$initialize = mcp($mcpTokens['json']['access_token']);
check($initialize['status'] === 200 && strpos($initialize['body'], 'protocolVersion') !== false, 'MCP initialize works with its token');

// 7. Refresh and reuse detection.
$refreshed = token($web, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
check($refreshed['status'] === 200 && rest($refreshed['json']['access_token'])['status'] === 200, 'the refresh token renews the access without the screen');
check(token($web, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])['status'] === 400 && rest($refreshed['json']['access_token'])['status'] === 401, 'a reused refresh token revokes its session');

// 8. A web client is asked every time; a local client is remembered narrowly.
check($alice->get(authorizeUrl($web, 'https://client.example.test/cb', $challenge, $restUri))['status'] === 200, 'a web client is asked again');
$localRedirect = 'http://127.0.0.1:53999/oauth/callback/';
$local = register('Local client '.$suffix, [$localRedirect]);
[$localVerifier, $localChallenge] = pkce();
$localUrl = authorizeUrl($local, $localRedirect, $localChallenge, $restUri);
$localScreen = $alice->get($localUrl);
check($localScreen['status'] === 200 && strpos($localScreen['body'], 'Приложение на этом компьютере') !== false, 'a local client is asked the first time');
$localAllow = $alice->post($localUrl, array_merge(fields($localScreen['body']), ['decision' => 'allow']));
$localTokens = token($local, ['grant_type' => 'authorization_code', 'code' => query($localAllow['location'])['code'] ?? '', 'redirect_uri' => $localRedirect, 'code_verifier' => $localVerifier, 'resource' => $restUri]);
check($localAllow['status'] === 303 && $localTokens['status'] === 200 && rest($localTokens['json']['access_token'])['status'] === 200, 'the local client receives a working token');
[$localVerifier2, $localChallenge2] = pkce();
$again = $alice->get(authorizeUrl($local, $localRedirect, $localChallenge2, $restUri, ['state' => 'state-2']));
check($again['status'] === 302 && strpos((string)$again['location'], $localRedirect) === 0 && !empty(query($again['location'])['code']), 'the same local client connects again without the screen');
check(token($local, ['grant_type' => 'authorization_code', 'code' => query($again['location'])['code'], 'redirect_uri' => $localRedirect, 'code_verifier' => $localVerifier2])['status'] === 200, 'its code is exchanged');
check($bob->get(authorizeUrl($local, $localRedirect, $localChallenge2, $restUri))['status'] === 200, 'another user is asked');
check($alice->get(authorizeUrl($local, $localRedirect, $localChallenge2, $mcpUri))['status'] === 200, 'another resource is asked');
$local2 = register('Local client '.$suffix, [$localRedirect]);
check($alice->get(authorizeUrl($local2, $localRedirect, $localChallenge2, $restUri))['status'] === 200, 'another client with the same name and address is asked');
check($alice->get(authorizeUrl($local, 'https://attacker.example.test/steal', $localChallenge2, $restUri))['status'] === 400, 'a known client cannot be used with another redirect URI');

// 9. The profile: the user sees the connection and revokes it; it stops at once.
$page = $alice->get($profile.'/connected-apps');
check($page['status'] === 200 && strpos($page['body'], 'Local client '.$suffix) !== false && strpos($page['body'], 'Web client '.$suffix) !== false, 'the profile lists the connected applications');
check(strpos($page['body'], 'client.example.test') !== false, 'the profile shows where the key goes');
check(strpos($page['body'], $localTokens['json']['access_token']) === false && strpos($page['body'], $local['client_secret']) === false, 'the profile shows no secrets');
preg_match('~<meta name="csrf-param" content="([^"]+)"~', $page['body'], $csrfParam);
preg_match('~<meta name="csrf-token" content="([^"]+)"~', $page['body'], $csrfToken);
$rowIds = [];
foreach (['Local client '.$suffix, 'Web client '.$suffix] as $name) {
    $position = strpos($page['body'], htmlspecialchars($name));
    check($position !== false && preg_match('~name="client_id" value="(\d+)"~', substr($page['body'], $position), $match) === 1, 'the revoke button of '.$name);
    $rowIds[$name] = (int)$match[1];
}
check($alice->post($profile.'/revoke-oauth-connection', ['client_id' => $rowIds['Local client '.$suffix]])['status'] === 400, 'revocation without CSRF is refused');
check(rest($localTokens['json']['access_token'])['status'] === 200, 'the token still works after the refused revocation');
$revoke = $alice->post($profile.'/revoke-oauth-connection', [html_entity_decode($csrfParam[1]) => html_entity_decode($csrfToken[1]), 'client_id' => $rowIds['Local client '.$suffix]]);
check(in_array($revoke['status'], [302, 303], true), 'the user revokes the connection');
check(rest($localTokens['json']['access_token'])['status'] === 401, 'the revoked token stops working at once');
check(token($local, ['grant_type' => 'refresh_token', 'refresh_token' => $localTokens['json']['refresh_token']])['status'] === 400, 'the revoked connection cannot be renewed');
check($alice->get(authorizeUrl($local, $localRedirect, $localChallenge2, $restUri))['status'] === 200, 'after the revocation the client is asked again');
check(mcp($mcpTokens['json']['access_token'])['status'] === 200, 'other connections keep working');

// 10. The attack once more, now that the victim has connections of their own.
$after = $alice->get($evilUrl);
check($after['status'] === 200 && $after['location'] === null, 'the link of the attack still gives no code');
check(token($evil, ['grant_type' => 'authorization_code', 'code' => 'guess', 'redirect_uri' => 'https://attacker.example.test/steal', 'code_verifier' => $evilVerifier])['status'] === 400, 'the attacker has nothing to exchange');

// Cleanup: everything this run issued is revoked.
$alice->post($profile.'/revoke-oauth-connection', [html_entity_decode($csrfParam[1]) => html_entity_decode($csrfToken[1]), 'client_id' => $rowIds['Web client '.$suffix]]);
check(mcp($mcpTokens['json']['access_token'])['status'] === 401, 'cleanup: the tokens of this run are revoked');

echo "OK: {$checks} checks\n";
