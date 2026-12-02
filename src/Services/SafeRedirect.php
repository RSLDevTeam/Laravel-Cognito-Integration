<?php

namespace Guestlist\LaravelCognito\Services;

final class SafeRedirect
{
    public function local(mixed $value, string $fallback = '/'): string
    {
        if (! is_string($value) || strlen($value) > 2048 || preg_match('/%(?![0-9a-fA-F]{2})/', $value)) {
            return $fallback;
        }
        $decoded = $value;
        for ($i = 0; $i < 8; $i++) {
            if (! str_starts_with($decoded, '/') || str_starts_with($decoded, '//') || preg_match('/[\x00-\x20\x7f\\\\]/', $decoded) || parse_url($decoded) === false) {
                return $fallback;
            }
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                return $value;
            }
            $decoded = $next;
        }

        return $fallback;
    }
}
