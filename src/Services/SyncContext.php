<?php

namespace RSL\LaravelCognito\Services;

final class SyncContext
{
    private int $depth = 0;

    public function active(): bool
    {
        return $this->depth > 0;
    }

    public function inbound(callable $callback): mixed
    {
        $this->depth++;
        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }
}
