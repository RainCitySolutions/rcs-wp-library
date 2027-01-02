<?php

declare(strict_types=1);

namespace RCS\WP\SiteGround;


/**
 * Implements filters for the SiteGound Security plugin.
 */
class SgSecurityFilters
{
    private const ROBOTS_CRAWLERS_OPTION = 'customSgCrawlers';

    public function __construct()
    {
        /*
         * Adds to the list of robots used by SiteGound while determining if
         * a request from a bot or a Human.
         *
         * The intent is to more accurately count Human vs Bot traffic in the
         * weekly email.
         *
         * The additions to the list is updated by the SgBotCronJob.
         */
        \add_filter(
            'sg_security_custom_crawlers',
            fn(array $crawlers) => [
                ...\get_option(self::ROBOTS_CRAWLERS_OPTION, []),
                ...$crawlers
            ]
        );
    }

    /**
     * Fetch the current set of crawler names.
     *
     * @return string[]
     */
    public function getCrawlerList(): array
    {
        return \get_option(self::ROBOTS_CRAWLERS_OPTION, []);
    }

    /**
     * Update the list of crawlers to include thos in the provided list.
     *
     * @param string[] $crawlers A list of crawler names to add
     *
     * @return void
     */
    public function updateCrawlerList(array $crawlers): void
    {
        $lcBots = \array_map(
            'strtolower',
            \array_filter(
                \array_keys($crawlers),
                fn($bot) => 3 <= strlen($bot)
            )
        );

        $bots = \array_unique(
            [
                ...$this->getCrawlerList(),
                ...$lcBots
            ]
        );

        \sort($bots);

        \update_option(self::ROBOTS_CRAWLERS_OPTION, $bots);
    }
}
