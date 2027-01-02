<?php

declare(strict_types=1);

namespace RCS\WP\SiteGround;

use Psr\Log\LoggerInterface;
use RCS\WP\CronJob;
use RCS\WP\SiteGround\BotScan\BotScan;

/**
 * Once a day, reads the most recent access log searching for robots. The
 * list of robots is saved off so this it can be used by the
 * SgSecurityFilters class when SiteGround fires the
 * 'sg_security_custom_crawlers' filter.
 */
class SgBotCronJob extends CronJob
{
    private const CRON_JOB_HOOK = 'WsclSgSecurityDailyCron';

    public function __construct(
        private readonly SgSecurityFilters $filtersHelper,
        LoggerInterface $logger
    ) {
        parent::__construct($logger);

        $this->initializeCronJob(self::CRON_JOB_HOOK, 'daily');
    }

    protected function runJob(): void
    {
        $now = new \DateTimeImmutable();
        $pattern = \sprintf(
            '/.*-%s-%s-%s.gz$/',
            $now->format('Y'),
            $now->format('m'),
            $now->format('d')
        );

        $botScan = new BotScan(ABSPATH . '../logs', $pattern);

        $bots = $botScan->fetchBots();

        if (!empty($bots)) {
            $this->filtersHelper->updateCrawlerList(array_keys($bots));
        }
    }
}
