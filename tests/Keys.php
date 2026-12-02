<?php

namespace Guestlist\LaravelCognito\Tests;

final class Keys
{
    private static ?string $private = null;

    public static function private(): string
    {
        if (self::$private === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, self::$private);
        }

        return self::$private;
    }

    public static function jwk(string $kid = 'test-key'): array
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_private(self::private()));
        $encode = fn ($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

        return ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256', 'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e'])];
    }
}
