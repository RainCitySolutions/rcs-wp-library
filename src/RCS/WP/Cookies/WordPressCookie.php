<?php

declare(strict_types=1);

namespace RCS\WP\Cookies;

use RuntimeException;
use Psr\Log\LoggerInterface;

/**
 * Class used to manage cookies within a WordPress environment.
 *
 * The value used for the HTTP cookie is a unique hash value. The hash value
 * is then used as the key for the actual value which is stored in the
 * WordPress database. This prevents any internal data from being used in the
 * cookie value and keeps the HTTP cookie value to a fixed length.
 */
class WordPressCookie
{
    /**
     * Pattern a cookie value must match to be accepted as a hash value.
     * Matches the output of hash('sha256', ...): 64 lowercase hex characters.
     */
    private const HASH_PATTERN = '/^[0-9a-f]{64}$/D';
    public const COOKIE_PREFIX = '_cprn_cookie_';
    private const DB_TABLE = 'rcs_wp_cookie';

    private string $hashValue;

    /**
     * Constructs an instance of WordPressCookie.
     *
     * If the cookie has previously been set and its value is a valid hash
     * value, the value of the cookie is used as the hash value. Otherwise
     * (the cookie is missing, or its value is malformed or has been tampered
     * with), assuming no data has been sent to the browser, a new hash value
     * is created and the cookie is set to that value, replacing any invalid
     * value.
     *
     * @param string $cookieName The name of the cookie.
     * @param string $hashKey A key to be used in creating the hash value.
     * @param int $lifetime The time, in seconds, before the cookie should expire. Defaults to 24 hours.
     * @param string $path The HTTP path the cookie should apply to. Defaults to '/'.
     *
     * @throws WordPressCookieException Thrown if a valid cookie isn't
     *     currently set and cannot be set because data has already been sent
     *     to the browser. This would generally indicate that the object was
     *     instantiated at the wrong place in the code.
     */
    public function __construct(
        protected readonly LoggerInterface $logger,
        private string $cookieName,
        string $hashKey,
        private int $lifetime = 86400,
        string $path = '/'
    ) {
        $this->cookieName = $cookieName;
        $this->lifetime = $lifetime;

        if (self::isValidHash($_COOKIE[$this->cookieName] ?? null)) {
            $this->hashValue = $_COOKIE[$this->cookieName];
        } else {
            $file = '';
            $line = 0;

            if (\headers_sent($file, $line)) {
                $msg = \sprintf('Unable to create cookie, headers already sent, line %d in %s', $line, $file);
                $this->logger->warning($msg);
                throw new WordPressCookieException($msg);
            } else {
                $this->hashValue = \hash('sha256', $hashKey . '-' . \uniqid());

                \setcookie($this->cookieName, $this->hashValue, \time() + $this->lifetime, $path, '', false, true);
            }
        }
    }

    /**
     * Determines whether a value, such as one read from $_COOKIE, is a
     * well-formed hash value.
     *
     * Cookie values come from the client and cannot be trusted. $_COOKIE
     * entries can also be arrays (e.g. "name[]=x"), so the type is checked
     * before the format.
     */
    public static function isValidHash(mixed $value): bool
    {
        return \is_string($value) && \preg_match(self::HASH_PATTERN, $value) === 1;
    }

    /**
     * Gets the value for the cookie.
     *
     * @return NULL|mixed Returns the value or null if the value does not exist.
     */
    public function getCookieValue(): mixed
    {
        $value = null;

        $cookieObj = $this->getCookieFromDb($this->hashValue);

        if ($cookieObj) {
            if ($cookieObj->hasExpired()) {
                $this->removeCookieFromDb($this->hashValue);
            } else {
                $value = $cookieObj->getValue();
            }
        } else {
            /** @var false|CookieObject $entry */
            $entry = \get_option(self::COOKIE_PREFIX . $this->hashValue);

            if (false !== $entry) {
                if (!$entry->hasExpired()) {
                    $value = $entry->getValue();
                    self::addCookieToDb($this->hashValue, $entry);
                }

                \delete_option(self::COOKIE_PREFIX . $this->hashValue);
            }
        }

        return $value;
    }

    /**
     * Sets the value for the cookie.
     *
     * @param mixed $value The value to be associated with the cookie.
     *
     * @return boolean Returns true if the value is saved, otherwise returns false.
     */
    public function setCookieValue(mixed $value): bool
    {
        $cookie = new CookieObject($value, $this->lifetime);

        return $this->addCookieToDb($this->hashValue, $cookie);
    }

    /**
     * Delete the cookie value.
     *
     * Removes the value associated with the cookie.
     */
    public function deleteCookieValue(): void
    {
        $this->removeCookieFromDb($this->hashValue);
        \delete_option(self::COOKIE_PREFIX . $this->hashValue);
    }

    /**
     * Delete any expired cookies.
     * 
     * @return int The number of cookies deleted
     */
    public static function deleteExpiredCookies(): int
    {
        global $wpdb;

        $table = $wpdb->prefix . self::DB_TABLE;

        $deletedRows = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE expires < %d",
                \time()
            )
        );

        return $deletedRows;
    }

    /**
     * Adds a cookie to the database.
     * 
     * Currently public to facility migration of non-db cookies.
     * 
     * @param string $hashKey
     * @param CookieObject $cookie 
     * 
     * @return bool Returns true if the cookie was added or updated,
     *      otherwise returns false.
     */
    public static final function addCookieToDb(string $hashKey, CookieObject $cookie): bool
    {
        global $wpdb;

        $data = [
            'hash_key' => $hashKey,
            'expires' => $cookie->getExpires(),
            'value' => maybe_serialize($cookie->getValue())
        ];

        $format = [
            '%s',
            '%d',
            '%s'
        ];

        $rowCnt = $wpdb->replace($wpdb->prefix . self::DB_TABLE, $data, $format);

        if (0 == $rowCnt) {
            $rowCnt = $wpdb->insert($wpdb->prefix . self::DB_TABLE, $data, $format);
        }

        return 0 != $rowCnt;
    }

    private function getCookieFromDb(string $hashKey): ?CookieObject
    {
        global $wpdb;
        $result = null;
        $table = $wpdb->prefix . self::DB_TABLE;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT hash_key, expires, value FROM {$table} WHERE hash_key = %s",
                $hashKey
            ),
            OBJECT
        );

        if ($row) {
            $result = CookieObject::fromStdClass($row);
        }

        return $result;
    }

    private function removeCookieFromDb(string $hashKey): void
    {
        global $wpdb;

        $wpdb->delete($wpdb->prefix . self::DB_TABLE, ['hash_key' => $hashKey], ['%s']);
    }
}

/**
 * Exception thrown if a WordPressCookie object is instantiated but the cookie
 * is not currently set (or is invalid) and cannot be set because data has
 * already been sent to the browser.
 */
class WordPressCookieException extends RuntimeException {}
