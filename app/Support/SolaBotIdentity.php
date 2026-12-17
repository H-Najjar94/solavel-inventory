<?php

namespace App\Support;

/** A short-lived signed note that tells Solavel's help window which signed-in person is asking. Ids only, no access. */
final class SolaBotIdentity
{
    private const SECONDS = 600;

    /** @return array{token:string,seconds:int,person:string}|null */
    public static function issue(string $app, string $secret, int $user, int $organization, bool $local = false): ?array
    {
        if (strlen($secret) < 32 || $user <= 0) {
            return null;
        }
        $body = rtrim(strtr(base64_encode(json_encode(['app' => $app, 'user' => $user, 'org' => $organization, 'exp' => time() + self::SECONDS] + ($local ? ['local' => true] : []), JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return [
            'token' => $body.'.'.hash_hmac('sha256', 'solabot-identity-v1|'.$body, $secret),
            'seconds' => self::SECONDS,
            // Keeps one person's conversation apart from another's in the same browser.
            'person' => substr(hash_hmac('sha256', 'solabot-person|'.$app.'|'.$user.'|'.$organization, $secret), 0, 16),
        ];
    }
}
