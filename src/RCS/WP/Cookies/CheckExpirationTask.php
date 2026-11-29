<?php

declare(strict_types=1);

namespace RCS\WP\Cookies;

use Override;
use Psr\Log\LoggerInterface;
use RCS\Traits\SerializeAsArrayTrait;
use RCS\WP\BgProcess\BgProcessInterface;
use RCS\WP\BgProcess\BgTaskInterface;

/**
 * Background task to check a set of cookie options and remove any which have
 * expired.
 */
class CheckExpirationTask implements BgTaskInterface
{
    use SerializeAsArrayTrait;

    /**
     * 
     * @param string[] $optionNames 
     */
    public function __construct(
        private array $optionNames
    ) {}

    #[Override]
    public function run(BgProcessInterface $bgProcess, LoggerInterface $logger, array $params): bool
    {
        foreach ($this->optionNames as $optionName) {
            /** @var false|CookieObject $cookie */
            $cookie = \get_option($optionName);

            if (
                false !== $cookie &&
                $cookie->hasExpired()
            ) {
                \delete_option($optionName);
            }
        }

        return true;
    }
}
