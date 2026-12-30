<?php

declare(strict_types=1);

namespace Laravel\Sanctum;

/**
 * Stands in for Sanctum's model, which is no dependency of this package.
 * Loaded only when the real class is absent. Knows no token until a test
 * names one.
 */
class PersonalAccessToken
{
    /** @var array<string, object> token => user */
    public static array $users = [];

    public function __construct(public ?object $tokenable)
    {
    }

    public static function findToken(string $token): ?self
    {
        return isset(self::$users[$token]) ? new self(self::$users[$token]) : null;
    }
}
