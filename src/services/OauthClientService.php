<?php

namespace skeeks\cms\oauth2\services;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\models\CmsOauthRefreshToken;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use yii\base\BaseObject;
use yii\web\TooManyRequestsHttpException;

/**
 * Dynamic client registration: what a client may send, how often clients may
 * be registered and when a client nobody used is removed.
 *
 * Registration stays open (MCP clients register themselves), so a registered
 * client proves nothing about who it is: its name is only a label it chose.
 */
class OauthClientService extends BaseObject
{
    /** Clients registered through the registration endpoint; other packages use their own prefixes. */
    const DYNAMIC_ID_PREFIX = 'oauth_';

    const NAME_MAX_LENGTH = 100;
    const REDIRECT_URIS_MAX = 5;
    const REDIRECT_URI_MAX_LENGTH = 2000;
    const CLEANUP_BATCH = 500;

    /** @var Oauth2ServerComponent */
    public $server;

    /** A name a client sent about itself: one line of plain text of a bounded length. */
    public function normalizeName($name, int $maxLength = self::NAME_MAX_LENGTH): string
    {
        $name = is_scalar($name) ? (string)$name : '';
        if (!mb_check_encoding($name, 'UTF-8')) {
            $name = '';
        }
        // Control and invisible direction characters could hide or reorder what the user reads.
        $name = (string)preg_replace('/[\x00-\x1F\x7F\x{00AD}\x{200B}-\x{200F}\x{2028}-\x{202F}\x{2060}-\x{206F}\x{FEFF}]+/u', ' ', $name);
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) > $maxLength) {
            $name = rtrim(mb_substr($name, 0, $maxLength - 1)).'…';
        }
        return $name;
    }

    public function isAllowedRedirectUri($uri): bool
    {
        if (!is_string($uri) || $uri === '' || strlen($uri) > self::REDIRECT_URI_MAX_LENGTH || preg_match('/[\x00-\x20\x7F]/', $uri)) {
            return false;
        }
        $parts = parse_url($uri);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        // "https://site.ru@other.example/" reads as one host and goes to another; a fragment never reaches the client.
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        return $parts['scheme'] === 'https'
            || ($parts['scheme'] === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost'], true));
    }

    /**
     * Where the key goes: the host of a redirect URI as the user should read it.
     *
     * @return array `['host' => 'example.com', 'loopback' => bool]`
     */
    public function describeRedirectUri($uri): array
    {
        $parts = (array)parse_url((string)$uri);
        $host = strtolower((string)($parts['host'] ?? ''));
        $loopback = ($parts['scheme'] ?? '') === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true);
        if (isset($parts['port']) && !$loopback && (int)$parts['port'] !== 443) {
            $host .= ':'.(int)$parts['port'];
        }
        return ['host' => $host, 'loopback' => $loopback];
    }

    /**
     * @throws TooManyRequestsHttpException
     */
    public function assertRegistrationAllowed(?string $ip): void
    {
        $now = time();
        $perIp = (int)$this->server->registrationLimitPerIp;
        if ($perIp > 0 && $ip !== null && $ip !== '' && $this->hasRegisteredIp()) {
            $count = (int)CmsOauthClient::find()
                ->andWhere(['registered_ip' => $ip])
                ->andWhere(['>', 'created_at', $now - 3600])
                ->count();
            if ($count >= $perIp) {
                throw new TooManyRequestsHttpException('Too many client registrations from this address. Try again later.');
            }
        }
        $perDay = (int)$this->server->registrationLimitPerDay;
        if ($perDay > 0) {
            $count = (int)CmsOauthClient::find()->andWhere(['>', 'created_at', $now - 86400])->count();
            if ($count >= $perDay) {
                throw new TooManyRequestsHttpException('Too many client registrations on this site. Try again later.');
            }
        }
    }

    public function hasRegisteredIp(): bool
    {
        try {
            $table = CmsOauthClient::getDb()->getTableSchema(CmsOauthClient::tableName());
            return $table !== null && isset($table->columns['registered_ip']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Removes dynamically registered clients that never received a token and
     * are older than `unusedClientLifetime`. Their unused codes and consents go
     * with them. Clients of other packages (another id prefix) are not touched.
     */
    public function cleanupUnused(): int
    {
        $lifetime = (int)$this->server->unusedClientLifetime;
        if ($lifetime <= 0) {
            return 0;
        }
        try {
            $query = CmsOauthClient::find()
                ->select(['id', 'client_id'])
                ->andWhere(['<', 'created_at', time() - $lifetime])
                ->andWhere(['not in', 'id', CmsOauthAccessToken::find()->select('client_id')])
                ->orderBy(['id' => SORT_ASC])
                ->limit(self::CLEANUP_BATCH)
                ->asArray();
            if ($this->server->supportsRefreshTokens()) {
                $query->andWhere(['not in', 'id', CmsOauthRefreshToken::find()->select('client_id')]);
            }
            $ids = [];
            foreach ($query->all() as $row) {
                if (strncmp((string)$row['client_id'], self::DYNAMIC_ID_PREFIX, strlen(self::DYNAMIC_ID_PREFIX)) === 0) {
                    $ids[] = (int)$row['id'];
                }
            }
            return $ids ? CmsOauthClient::deleteAll(['id' => $ids]) : 0;
        } catch (\Throwable $e) {
            // Housekeeping must never fail a registration.
            \Yii::warning('OAuth client cleanup failed: '.$e->getMessage(), __METHOD__);
            return 0;
        }
    }
}
