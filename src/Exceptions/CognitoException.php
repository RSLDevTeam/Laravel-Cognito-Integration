<?php

namespace Guestlist\LaravelCognito\Exceptions;

final class CognitoException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Cognito operation failed: '.$reason);
    }
}
