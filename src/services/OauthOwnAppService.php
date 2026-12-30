<?php

namespace skeeks\cms\oauth2\services;

use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use yii\base\BaseObject;

/**
 * "Own application": a client the owner of the installation made and declared
 * in the configuration of the server (`oauth2Server.ownApps`), for example the
 * owner's second site that signs people in here.
 *
 * Only the configuration makes an application own. Nothing a client sends at
 * registration or in a request does, and nothing stored with the client in
 * the database does: its name, scopes and redirect URIs are not looked at to
 * decide it. A request of an own application gets the short consent screen
 * only when everything it asks is inside what the configuration declares for
 * that `client_id`; anything else gets the ordinary strict screen.
 *
 * It changes only the words of the screen. The confirmation, CSRF, the signed
 * request, PKCE, the ban for a login on behalf of a user and the rule of the
 * remembered consent are the same for every client.
 *
 * AGENTS.md, "Own applications".
 */
class OauthOwnAppService extends BaseObject
{
    /** @var Oauth2ServerComponent */
    public $server;

    /**
     * The presentation of the short screen for a validated authorization
     * request, or null when the request must get the strict screen.
     *
     * @param array $authorization the canonical request (OauthConsentService::normalizeRequest)
     * @param string $serverHost the host of this installation, for the `{server}` mark
     * @return array|null `['title', 'access' => string[], 'notes' => string[], 'revoke' => string, 'site' => string]`
     */
    public function match(CmsOauthClient $client, array $authorization, string $serverHost = ''): ?array
    {
        $clientId = (string)$client->client_id;
        $apps = (array)$this->server->ownApps;
        if ($clientId === '' || !isset($apps[$clientId]) || !is_array($apps[$clientId])) {
            return null;
        }
        // A self-registered client is never own, even if somebody lists its id in the configuration.
        if (strncmp($clientId, OauthClientService::DYNAMIC_ID_PREFIX, strlen(OauthClientService::DYNAMIC_ID_PREFIX)) === 0) {
            return null;
        }
        $app = $apps[$clientId];

        $redirectUri = (string)($authorization['redirect_uri'] ?? '');
        $declaredUris = array_map('strval', array_values((array)($app['redirectUris'] ?? [])));
        if ($redirectUri === '' || !in_array($redirectUri, $declaredUris, true) || !$this->isOwnRedirectUri($redirectUri, !empty($app['allowLocalHttp']))) {
            return null;
        }

        $resource = $this->server->findResource((string)($app['resource'] ?? ''));
        if ($resource === null || $resource['uri'] !== rtrim((string)($authorization['resource'] ?? ''), '/')) {
            return null;
        }

        $declaredScopes = $this->server->normalizeScopes($app['scopes'] ?? []);
        $scopes = array_values(array_map('strval', (array)($authorization['scopes'] ?? [])));
        if (!$declaredScopes || !$scopes || array_diff($scopes, $declaredScopes) || array_diff($declaredScopes, $resource['scopes'])) {
            return null;
        }

        $site = $this->siteOf($redirectUri);
        $marks = ['{site}' => $site, '{server}' => $serverHost];
        $title = $this->text($app['title'] ?? '', $marks);
        $access = $this->lines($app['access'] ?? [], $marks);
        // Without its own words about the access there is nothing honest to show in place of the list of rights.
        if ($title === '' || !$access || $site === '') {
            return null;
        }
        return [
            'title' => $title,
            'access' => $access,
            'notes' => $this->lines($app['notes'] ?? [], $marks),
            'revoke' => $this->text($app['revoke'] ?? '', $marks),
            'site' => $site,
        ];
    }

    /** The only permitted parent is the exact origin of an opted-in, registered product. */
    public function modalOrigin(CmsOauthClient $client, array $request): ?string
    {
        if (($this->server->ownApps[$client->client_id]['modalLogin'] ?? false) !== true
            || !$this->match($client, $request) || !$client->allowsRedirectUri($request['redirect_uri'])) {
            return null;
        }
        if (!preg_match('~^(https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?)/~D', $request['redirect_uri'], $parts)) {
            return null;
        }
        return $parts[1];
    }

    /** https, or — only where the configuration allows it (a development stand) — http on this computer. */
    protected function isOwnRedirectUri(string $uri, bool $allowLocalHttp): bool
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($scheme === 'https') {
            return true;
        }
        return $allowLocalHttp && $scheme === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost'], true);
    }

    /** The site as a person reads it: the host, with the port when it is not the usual one. */
    protected function siteOf(string $uri): string
    {
        $parts = (array)parse_url($uri);
        $site = strtolower((string)($parts['host'] ?? ''));
        $usual = strtolower((string)($parts['scheme'] ?? '')) === 'https' ? 443 : 80;
        return $site !== '' && isset($parts['port']) && (int)$parts['port'] !== $usual ? $site.':'.(int)$parts['port'] : $site;
    }

    protected function lines($value, array $marks): array
    {
        $result = [];
        foreach ((array)$value as $line) {
            $line = $this->text($line, $marks);
            if ($line !== '') {
                $result[] = $line;
            }
        }
        return $result;
    }

    protected function text($value, array $marks): string
    {
        return is_scalar($value) ? trim(strtr((string)$value, $marks)) : '';
    }
}
