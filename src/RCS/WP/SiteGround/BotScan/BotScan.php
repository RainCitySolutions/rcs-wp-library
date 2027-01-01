<?php
declare(strict_types=1);
namespace RCS\WP\SiteGround\BotScan;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;


class BotScan
{
    public function __construct(
        private readonly string $logDir,
        private readonly string $logFilePattern
    ) {

    }

    /**
     * 
     * @return array<string, int>
     */
    public function fetchBots(): array
    {
        $botCounter = new BotCounter();
        $logGzFiles = $this->fetchLogFiles();

        foreach ($logGzFiles as $date => $filename) {
            $tmpLogFile = sys_get_temp_dir() . basename(str_replace('.gz', '.log', $filename));
            $logFile = $this->uncompress($filename, $tmpLogFile);

            $scanner = new LogFileScanner($logFile, $botCounter);
            $scanner->scanForBots();

            unlink($tmpLogFile);
        }

        return $botCounter->asArray();
    }

    /**
     * 
     * @return string[] An array of log files matching the pattern
     */
    private function fetchLogFiles(): array
    {
        $logFiles = [];

        $dirItor = new RecursiveDirectoryIterator(
            $this->logDir,
            FilesystemIterator::KEY_AS_FILENAME | FilesystemIterator::CURRENT_AS_FILEINFO | FilesystemIterator::SKIP_DOTS
        );
        $itor = new RecursiveIteratorIterator($dirItor);

        /** @var SplFileInfo $fileInfo  */
        foreach ($itor as $fileInfo) {
            if (preg_match($this->logFilePattern, $fileInfo->getFilename())) {
                $logFiles[] = $fileInfo->getRealPath();
            }
        }

        return $logFiles;
    }

    // Source - https://stackoverflow.com/q/11265914
    // Posted by Farzam Tahmasebmirza, modified by community. See post 'Timeline' for change history
    // Retrieved 2026-04-03, License - CC BY-SA 4.0

    private function uncompress(string $srcName, string $dstName): string
    {
        $sfp = gzopen($srcName, "rb");
        $fp = fopen($dstName, "w");

        while ($string = gzread($sfp, 4096)) {
            fwrite($fp, $string, strlen($string));
        }
        gzclose($sfp);
        fclose($fp);

        return $dstName;
    }
}
