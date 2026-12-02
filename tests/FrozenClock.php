<?php

namespace Guestlist\LaravelCognito\Tests;

use Psr\Clock\ClockInterface;

final class FrozenClock implements ClockInterface
{
    public int $timestamp = 1900000000;

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.$this->timestamp);
    }
}
