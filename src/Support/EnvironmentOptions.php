<?php

namespace RSL\LaravelCognito\Support;

use RSL\LaravelCognito\Exceptions\CognitoException;

final class EnvironmentOptions
{
    public static function strings(mixed $value): array
    {
        if (! is_string($value)) {
            throw new CognitoException('invalid_environment_list');
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== '')));
    }

    public static function roleMap(mixed $value): array
    {
        try {
            if (! is_string($value) || ! json_decode($value, false, 32, JSON_THROW_ON_ERROR) instanceof \stdClass) {
                throw new \UnexpectedValueException;
            }
            $map = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            foreach ($map as $remote => $roles) {
                if (trim((string) $remote) === '' || str_contains((string) $remote, ',')) {
                    throw new \UnexpectedValueException;
                }
                if (! is_string($roles) && (! is_array($roles) || ! array_is_list($roles) || $roles === [])) {
                    throw new \UnexpectedValueException;
                }
                foreach ((array) $roles as $role) {
                    if (! is_string($role) || trim($role) !== $role || $role === '') {
                        throw new \UnexpectedValueException;
                    }
                }
            }

            return $map;
        } catch (\Throwable) {
            throw new CognitoException('invalid_environment_role_map');
        }
    }
}
