<?php

declare(strict_types=1);

namespace RCS\WP\SiteGround\BotScan;

class LogLine
{
    // 1. Strip URLs and emails, so "+http://google.com/bot.html" can't match
    private const NOISE = '/\+?(?:https?:\/\/|www\.)[^\s;,)]+|[\w.+-]+@[\w-]+(?:\.[\w-]+)+/i';

    // 2. Known bots that the generic pattern would miss or truncate
    private const KNOWN = '/Facebot|NetAPI|Sogou web spider|Yahoo! Slurp|facebookexternalhit|meta-externalagent|Mediapartners-Google|Google-InspectionTool|GoogleOther|Chrome-Lighthouse|ChatGPT-User|Claude-User|Perplexity-User|WhatsApp|HeadlessChrome/i';

    // 3. Any token containing a bot-like keyword (excluding Cubot phones)
    private const GENERIC = '/(?<![\w.-])(?!cubot)[\w.-]*(?:bot|crawl|spider|slurp|scraper|fetcher|archiver)[\w.-]*/i';

    // 4. HTTP libraries and command-line tools
    private const TOOLS = '/^(?:curl|Wget|python-requests|python-urllib|Go-http-client|Apache-HttpClient|okhttp|axios|node-fetch|Scrapy|PostmanRuntime|libwww-perl|Java)(?=\/|\s|$)/i';

    private const BOT_PATTERNS = [
        '/compatible;\s*([^;()\/=]+)/i',      // xxxxx compatible; bingbot/1.0; xxxxxx
        '/\s*([^;()\/=]+)/i',                // Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07), AdsBot-Google (+http://www.google.com/adsbot.html)
        //        '/.*[ \(](.*bot.*?)\/(\d\.\d);?.*/i',       // xxxxx compatible; bingbot/1.0; xxxxxx
        //'/.*[ \(](.*bot.*?)\/(\d\.?\d?.*);.*/i',    // xxxxx compatible; SemrushBot/7~bl; xxxxxx
        //'/^(.*bot.*?)\/(\d\.\d)/i',
        //        '/compatible; (.*)\/(\d\.\d);?.*/i',        // (compatible; meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler))
        //        '/compatible; (.*);\+.*/i',                    //?PetalBot;+https://webmaster.petalsearch.com/site/petalbot)
        //        '/compatible; (.*);? ?.*/i',                    // xxxxxx (compatible; AdsBot-Google-Mobile; xxxxx
        //        '/^.*crawler.*/i'                           // Mozilla/5.0 (compatible; crawler)
        //        '/^(.* spider)\/(\d\.\d).*/i',                       // Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07)
        //        '/^(.*?) .*/i',                             // AdsBot-Google (+http://www.google.com/adsbot.html)
    ];

    /**
     * 
     * @param array<string, mixed> $data Array of log line data where the key
     *      identifies the part of the line the entry applies to.
     */
    public function __construct(
        private array $data
    ) {}


    public function isBot(): bool
    {
        $ua = $this->getUserAgent();

        return (1 == preg_match(self::KNOWN, $ua)) || (1 == preg_match(self::GENERIC, $ua));
    }

    public function getUserAgent(): string
    {
        return $this->data['requestHeader:User-Agent'] ?? '';
    }

    public function getResponeCode(): int
    {
        return intval($this->data['status']);
    }

    public function getBotTag(): ?string
    {
        $result = null;

        if ($this->isBot()) {
            $matches = [];
            $userAgent = $this->getUserAgent();
            $ua = preg_replace(self::NOISE, '', $userAgent) ?? $userAgent;

            foreach (self::BOT_PATTERNS as $pattern) {
                if (preg_match($pattern, $ua, $matches)) {
                    $result = trim($matches[1]);
                    break;
                }
            }

            if (!isset($result)) {
                $result = $ua;
            }
        }

        return $result;
    }

    public function getBotName(string $userAgent = ''): ?string
    {
        $result = null;
        $ua = preg_replace(self::NOISE, '', $userAgent) ?? $userAgent;

        foreach ([self::KNOWN, self::GENERIC, self::TOOLS] as $pattern) {
            $matches = [];

            if (preg_match($pattern, $ua, $matches)) {
                $result = $matches[0];
                break;
            }
        }

        return $result;
    }

    public function isRobotsTxt(): bool
    {
        return 1 == preg_match('/robots.txt/', $this->data['urlPath']);
    }
}
