<?php

declare(strict_types=1);

namespace RCS\WP\Cookies;

use Psr\Log\LoggerInterface;
use RCS\WP\BgProcess\BgProcess;

class CookieBgProcess extends BgProcess
{
    public function __construct(LoggerInterface $logger)
    {
        parent::__construct('rcs', 'CookieBgProcess', $logger);
    }
}
