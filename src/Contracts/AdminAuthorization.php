<?php

namespace Guestlist\LaravelCognito\Contracts;

interface AdminAuthorization
{
    /** Host must authorize the current actor; immutable remote username and action are supplied. */
    public function authorize(string $action, string $username): void;

    /** Persist the security audit; exceptions propagate, including after remote success. */
    public function audit(string $action, string $username, array $context): void;
}
