<?php
declare(strict_types=1);
namespace RCS\WP\SiteGround\BotScan;

use BenMorel\ApacheLogParser\Parser;

class LogFileScanner
{
    private const ACCEPTABLE_BOTS = [
        'AdsBot-Google',
        'Applebot',
        'bingbot',
        'DuckDuckBot',
        'Facebot',
        'Googlebot',
        'Googlebot-Image',
        'Pinterestbot',
        'Twitterbot',
        'Stripebot',
        'meta-webindexer'
    ];

    public function __construct(
        private readonly string $logfileName,
        private readonly BotCounter $botCounter
    ) {
    }

    public function scanForBots(): void
    {
        $handle = fopen($this->logfileName, "r");

        if ($handle) {
            $parser = new Parser("%a %{Host}i - %t \"%m %U %H\" %s %b \"%{Referer}i\" \"%{User-Agent}i\" %f");

            while (($line = fgets($handle)) !== false) {
                $logLine = $this->parseLine($parser, $line);

                if ($logLine?->isBot()) {
                    $tag = $logLine->getBotTag();

                    if (
                        !\in_array($tag, self::ACCEPTABLE_BOTS) &&
                        !$logLine->isRobotsTxt()
                    ) {
                        $this->botCounter->addBot($tag);
                    }
                }
            }
            fclose($handle);
        } else {
            // Error opening file
        }
    }

    private function parseLine(Parser $parser, string $line): ?LogLine
    {
        $logLine = null;

        try {
            $data = $parser->parse($line, true);

            $logLine = new LogLine($data);
        } catch (\InvalidArgumentException $e) {
            $x = 1;
        }

        return $logLine;
    }

}
