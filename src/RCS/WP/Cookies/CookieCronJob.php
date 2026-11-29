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
        private readonly CookieBgProcess $bgProcess,
        LoggerInterface $logger
    ) {
        parent::__construct($logger);
        parent::initializeCronJob('cprn_cookie_cron', 'daily');
    }

    #[Override]
    protected function runJob(): void
    {
        global $wpdb;

        $this->logger->info('Running CookieCronJob');

        $batchSize = 100;
        $dbBatchSize = 1000;
        $prefix = $wpdb->esc_like(WordPressCookie::COOKIE_PREFIX) . '%';

        $lastOptionId = 0;

        while (true) {
            $query = $wpdb->prepare(
                'SELECT option_id, option_name FROM %i WHERE option_id > %d AND option_name LIKE %s ORDER BY option_id ASC LIMIT %d',
                $wpdb->options,
                $lastOptionId,
                $prefix,
                $dbBatchSize
            );
            $rows = $wpdb->get_results($query, ARRAY_N);

            if (empty($rows)) {
                break;
            }

            /** @var string[] $batch */
            $batch = [];

            foreach ($rows as $row) {
                $lastOptionId = $row[0];    // option_id
                $batch[] = $row[1];

                if (count($batch) == $batchSize) {
                    $this->bgProcess->pushBatchToQueue([new CheckExpirationTask($batch)]);
                    $batch = [];
                }
            }

            if (!empty($batch)) {
                $this->bgProcess->pushBatchToQueue([new CheckExpirationTask($batch)]);
            }

            // Clear PHP array and internal $wpdb->last_result cache
            unset($rows);
            $wpdb->flush();
        }

        $this->bgProcess->dispatch();
    }
}
