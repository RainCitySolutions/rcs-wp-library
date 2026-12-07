<?php

declare(strict_types=1);

namespace RCS\WP\Cookies;

use Override;
use Psr\Log\LoggerInterface;
use RCS\WP\CronJob;

/**
 * A cron job to clean up expired cookies.
 *
 */
class CookieCronJob extends CronJob
{
    public function __construct(
        LoggerInterface $logger
    ) {
        parent::__construct($logger);

        if (WordPressCookie::cookieTableExists()) {
            parent::initializeCronJob('cprn_cookie_cron', 'daily');
        }
    }

    #[Override]
    protected function runJob(): void
    {
        $this->logger->info('Running CookieCronJob');

        $delCnt = WordPressCookie::deleteExpiredCookies();

        $this->logger->info('Deleted {cnt} expired cookies', ['cnt' => $delCnt]);
    }
}
