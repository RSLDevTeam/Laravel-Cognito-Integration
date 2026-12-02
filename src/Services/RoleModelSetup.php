<?php

namespace RSL\LaravelCognito\Services;

use ReflectionClass;
use RSL\LaravelCognito\Exceptions\CognitoException;
use Spatie\Permission\Traits\HasRoles;

/** Invoked only by the explicit setup command, never during application boot or login. */
final class RoleModelSetup
{
    public function install(string $class): bool
    {
        if (in_array(HasRoles::class, class_uses_recursive($class), true)) {
            return false;
        }
        $reflection = new ReflectionClass($class);
        foreach (['roles', 'permissions', 'assignRole', 'syncRoles', 'hasRole'] as $method) {
            if ($reflection->hasMethod($method)) {
                throw new CognitoException('existing_role_api_requires_custom_adapter');
            }
        }
        foreach (['role', 'roles', 'permission', 'permissions'] as $property) {
            if ($reflection->hasProperty($property)) {
                throw new CognitoException('existing_role_api_requires_custom_adapter');
            }
        }
        $file = $reflection->getFileName();
        $root = realpath(app_path());
        if (! is_string($file) || ! $root || ! str_starts_with(realpath($file) ?: '', $root.DIRECTORY_SEPARATOR) || ! is_writable($file)) {
            throw new CognitoException('host_user_model_not_editable');
        }
        $source = file_get_contents($file);
        if (! is_string($source)) {
            throw new CognitoException('host_user_model_not_editable');
        }
        $offset = 0;
        $found = false;
        $insert = null;
        $tokens = token_get_all($source, TOKEN_PARSE);
        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_CLASS && $token[2] >= $reflection->getStartLine() && $token[2] <= $reflection->getEndLine()) {
                $next = $index + 1;
                while (isset($tokens[$next]) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $next++;
                }
                $found = isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING && $tokens[$next][1] === $reflection->getShortName();
            }
            if ($found && $token === '{') {
                $insert = $offset + 1;
                break;
            }
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }
        if ($insert === null) {
            throw new CognitoException('host_user_model_not_editable');
        }
        if (str_starts_with(ltrim(substr($source, $insert)), 'use \\Spatie\\Permission\\Traits\\HasRoles;')) {
            return false;
        }
        $patched = substr($source, 0, $insert)."\n    use \\Spatie\\Permission\\Traits\\HasRoles;\n".substr($source, $insert);
        if (token_get_all($patched, TOKEN_PARSE) === []) {
            throw new CognitoException('host_user_model_not_editable');
        }
        $temporary = tempnam(dirname($file), '.cognito-roles-');
        try {
            if ($temporary === false || file_put_contents($temporary, $patched, LOCK_EX) === false || ! chmod($temporary, fileperms($file) & 0777) || ! rename($temporary, $file)) {
                throw new CognitoException('host_user_model_not_editable');
            }
        } finally {
            if (is_string($temporary) && file_exists($temporary)) {
                unlink($temporary);
            }
        }

        return true;
    }
}
