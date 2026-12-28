<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Support\Logger;
use SiteAnvil\Web\Users;

/**
 * Applies a control-plane password change queued by the web app.
 * The web database user cannot write users.password_hash.
 * The job carries a short-lived HMAC signed with the config secret, so a state-database
 * writer cannot forge a new hash without the config file.
 */
final class SetPassword implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $userId = isset($payload['user_id']) && is_numeric($payload['user_id']) ? (int) $payload['user_id'] : 0;
        $username = is_string($payload['username'] ?? null) ? trim($payload['username']) : '';
        $hash = is_string($payload['password_hash'] ?? null) ? $payload['password_hash'] : '';
        $expires = isset($payload['expires_at']) && is_numeric($payload['expires_at']) ? (int) $payload['expires_at'] : 0;
        $signature = is_string($payload['signature'] ?? null) ? $payload['signature'] : '';

        if ($userId < 1 || $username === '') {
            throw new \RuntimeException('Missing user in the password change job.');
        }

        if ($expires < time() || $expires > time() + 600) {
            throw new \RuntimeException('The password change request has expired.');
        }

        if ($hash === '' || strlen($hash) > 255 || password_get_info($hash)['algo'] === null) {
            throw new \RuntimeException('Invalid password hash in the password change job.');
        }

        $config = Config::load();
        $message = $userId . '|' . $username . '|' . $hash . '|' . $expires;
        $expected = hash_hmac('sha256', $message, $config->secret());

        if ($signature === '' || !hash_equals($expected, $signature)) {
            throw new \RuntimeException('Invalid password change signature.');
        }

        $users = new Users(Db::connect($config));
        $user = $users->findById($userId);

        if ($user === null || (string) $user['username'] !== $username) {
            throw new \RuntimeException('The user for this password change does not exist.');
        }

        $users->setPasswordHash($userId, $hash);
        $log->info("Password changed for user {$username}");

        return ['user_id' => $userId, 'username' => $username, 'changed' => true];
    }
}
