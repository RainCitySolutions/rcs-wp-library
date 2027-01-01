<?php
declare(strict_types=1);
namespace RCS\WP\SiteGround\BotScan;

class BotCounter
{
    /** @var array<string, int> */
    private array $botCounts = [];

    public function __construct()
    {
    }

    public function addBot(string $bot): void
    {
        if (!\array_key_exists($bot, $this->botCounts)) {
            $this->botCounts[$bot] = 0;
        }

        $this->botCounts[$bot]++;
    }

    /**
     * 
     * @return array<string, int>
     */
    public function asArray(): array
    {
        return $this->botCounts;
    }

    public function dumpCounts(): void
    {
        ksort($this->botCounts);

        foreach ($this->botCounts as $bot => $cnt) {
            if ($cnt > 50) {
                echo "{$bot} => {$cnt}" . PHP_EOL;
            }
        }
    }
}

