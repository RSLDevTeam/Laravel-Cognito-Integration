<?php

namespace RSL\LaravelCognito\Services;

final class SyncContext
{
    private int $depth = 0;

    private ?string $outboundUser = null;

    public function active(): bool
    {
        return $this->depth > 0;
    }

    public function outboundUserId(): ?string
    {
        return $this->outboundUser;
    }

    public function outbound(string $userId, callable $callback): mixed
    {
        $previous = $this->outboundUser;
        $this->outboundUser = $userId;
        try {
            return $callback();
        } finally {
            $this->outboundUser = $previous;
        }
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
