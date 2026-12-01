<?php

declare(strict_types=1);

namespace RCS\WP\Cookies;

use RCS\Traits\SerializeAsArrayTrait;

/**
 * This class represents the cookie data stored in the database.
 *
 */
class CookieObject
{
    use SerializeAsArrayTrait;

    private int $expires;

    public function __construct(
        private mixed $value,
        int $lifetime

    ) {
        $this->expires = \time() + $lifetime;
    }

    public function getExpires(): int
    {
        return $this->expires;
    }

    public function hasExpired(): bool
    {
        return \time() > $this->expires;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public static function fromStdClass(\stdClass $obj): CookieObject
    {
        $cookieObj = new CookieObject(maybe_unserialize($obj->value), 0);
        $cookieObj->expires = intval($obj->expires);

        return $cookieObj;
    }
}
