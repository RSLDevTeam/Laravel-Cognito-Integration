<?php

namespace RSL\LaravelCognito\Services;

use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;

/** Update only the website-managed keys, retaining unrelated environment entries. */
final class EnvironmentSettings
{
    public function save(#[\SensitiveParameter] array $values): void
    {
        $path = app()->environmentFilePath();
        $files = new Filesystem;
        $files->ensureDirectoryExists(storage_path('app/cognito'), 0700);
        $lock = fopen(storage_path('app/cognito/environment.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open environment settings lock.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock environment settings.');
            }
            $content = is_file($path) ? $files->get($path) : '';
            Dotenv::parse($content);
            $updates = [];
            foreach ($values as $key => $value) {
                $name = 'COGNITO_'.strtoupper($key);
                $updates[$name] = $this->encode($value);
            }
            // Consume full quoted values, including multiline ones, before matching another key.
            $pattern = <<<'REGEX'
~^[\t ]*(?:export[\t ]+)?["']?([A-Za-z0-9_.]+)["']?[\t ]*=[\t ]*(?:"(?:\\[\s\S]|[^"\\])*"|'[^']*'|[^\r\n]*)(?:[\t ]*\#[^\r\n]*)?[\t ]*\r?$~m
REGEX;
            $seen = [];
            $content = preg_replace_callback($pattern, function ($match) use ($updates, &$seen) {
                $name = $match[1];
                if (! array_key_exists($name, $updates)) {
                    return $match[0];
                }
                $seen[$name] = true;

                return $name.'='.$updates[$name];
            }, $content);
            if ($content === null) {
                throw new RuntimeException('Cannot update environment settings.');
            }
            foreach (array_diff_key($updates, $seen) as $name => $value) {
                $content = rtrim($content, "\r\n")."\n".$name.'='.$value."\n";
            }
            Dotenv::parse($content);
            // Invalidate before writing: failures must never mark stale cached values as confirmed.
            $cache = app()->getCachedConfigPath();
            if (is_file($cache) && ! $files->delete($cache)) {
                throw new RuntimeException('Cannot clear cached configuration.');
            }
            $files->replace($path, $content, 0600);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function encode(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $value = implode(',', $value);
        }

        return '"'.str_replace(['\\', '"', '$', "\r", "\n"], ['\\\\', '\\"', '\\$', '\\r', '\\n'], $value).'"';
    }
}
