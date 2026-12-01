<?php

declare(strict_types=1);

namespace RCS\WP\Cookies\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RCS\WP\Cookies\CookieObject;
use RCS\WP\Cookies\WordPressCookie;
use RCS\WP\Cookies\WordPressCookieException;
use RuntimeException;

/*
 * WordPressCookie keeps cookie values in a custom database table ($wpdb).
 * Values written by the prior option-based storage are still honoured on read:
 * a WordPress option (a CookieObject) is read as a fallback, migrated into the
 * table if it hasn't expired, and then deleted. Transients are no longer used
 * at all.
 *
 * Test approach:
 *
 *   - $wpdb is a Mockery mock of a class named "wpdb". fakeDb() wires it to an
 *     in-memory table so behaviour can be asserted on the rows themselves;
 *     tests that care about the exact SQL, table name, formats or return-value
 *     handling set strict expectations on a bare mock from makeWpdb().
 *   - WordPress functions (get_option, delete_option) and PHP internals
 *     (time, uniqid, setcookie, headers_sent) are stubbed with Brain Monkey,
 *     which is built on Patchwork. The internals must be listed under
 *     "redefinable-internals" in patchwork.json.
 *   - maybe_serialize()/maybe_unserialize() get a small stand-in that mirrors
 *     WordPress: arrays and objects are serialized, everything else is
 *     passed through untouched.
 *   - The WordPress OBJECT constant is defined in setUp() if it is missing.
 *
 * Limitations:
 *
 *   - Patchwork passes arguments by value, so the by-reference $file/$line
 *     arguments of headers_sent() can't be populated. The class sees '' and 0
 *     for them, so tests match the message format rather than values.
 *   - The fake table stores values as given. A real MySQL column returns
 *     strings, so type fidelity for scalars needs an integration test.
 */

#[CoversClass(WordPressCookie::class)]
#[CoversClass(WordPressCookieException::class)]
#[UsesClass(CookieObject::class)]
final class WordPressCookieTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const COOKIE_NAME = 'my_cookie';
    private const HASH_KEY = 'secret-key';
    private const EXISTING_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER_HASH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const OPTION_PREFIX = '_cprn_cookie_';
    private const TABLE_PREFIX = 'wp_';
    private const TABLE = 'wp_rcs_wp_cookie';
    private const NOW = 1_000;
    private const HEADERS_SENT_MESSAGE = '/^Unable to create cookie, headers already sent, line \d+ in /';

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $_COOKIE = [];
        $this->logger = $this->createMock(LoggerInterface::class);

        if (!\defined('OBJECT')) {
            \define('OBJECT', 'OBJECT');
        }

        Functions\when('maybe_serialize')->alias(
            static fn(mixed $v): mixed => (\is_array($v) || \is_object($v)) ? \serialize($v) : $v
        );
        Functions\when('maybe_unserialize')->alias(
            static fn(mixed $v): mixed => (\is_string($v) && \preg_match('/^(a|O):\d+:/', $v) === 1)
                ? \unserialize($v)
                : $v
        );
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        unset($GLOBALS['wpdb']);
        Monkey\tearDown();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeCookie(int $lifetime = 86400, string $path = '/'): WordPressCookie
    {
        return new WordPressCookie($this->logger, self::COOKIE_NAME, self::HASH_KEY, $lifetime, $path);
    }

    private function withExistingCookie(int $lifetime = 86400): WordPressCookie
    {
        $_COOKIE[self::COOKIE_NAME] = self::EXISTING_HASH;
        return $this->makeCookie($lifetime);
    }

    private static function hashFor(string $uniqid): string
    {
        return hash('sha256', self::HASH_KEY . '-' . $uniqid);
    }

    private static function optionKey(string $hash): string
    {
        return self::OPTION_PREFIX . $hash;
    }

    /**
     * Builds a table row the way the class stores it.
     *
     * @return array{hash_key: string, expires: int, value: mixed}
     */
    private static function row(string $hash, mixed $value, int $expires): array
    {
        return [
            'hash_key' => $hash,
            'expires' => $expires,
            'value' => (\is_array($value) || \is_object($value)) ? \serialize($value) : $value,
        ];
    }

    /** Stubs headers_sent() (the new-cookie path asks it). */
    private function headersSent(bool $sent): void
    {
        Functions\when('headers_sent')->justReturn($sent);
    }

    /**
     * Stubs time() with a controllable clock and returns a reference to it.
     * Assign to the returned variable to move time.
     */
    private function &clock(int $start = self::NOW): int
    {
        $now = $start;
        Functions\when('time')->alias(static function () use (&$now): int {
            return $now;
        });
        return $now;
    }

    /**
     * Stubs setcookie() and returns a reference to the list of recorded calls.
     *
     * @return list<array<int, mixed>>
     */
    private function &recordSetcookie(): array
    {
        $calls = [];
        Functions\when('setcookie')->alias(static function (...$args) use (&$calls): bool {
            $calls[] = $args;
            return true;
        });
        return $calls;
    }

    /**
     * Installs a bare $wpdb mock (with the table prefix) as the global.
     * Callers add their own expectations.
     */
    private function makeWpdb(): MockInterface
    {
        $wpdb = Mockery::mock('wpdb');
        $wpdb->prefix = self::TABLE_PREFIX;
        $GLOBALS['wpdb'] = $wpdb;

        return $wpdb;
    }

    /**
     * Installs a $wpdb mock backed by an in-memory table and returns a
     * reference to the rows, keyed by hash_key.
     *
     * The fake understands exactly the statements the class issues: a
     * prepared SELECT by hash_key and a prepared "DELETE ... expires < N".
     * replace() reports 1 for a new row and 2 for an overwrite, like MySQL.
     *
     * @return array<string, array{hash_key: string, expires: int, value: mixed}>
     */
    private function &fakeDb(): array
    {
        /** @var array<string, array{hash_key: string, expires: int, value: mixed}> $rows */
        $rows = [];
        $wpdb = $this->makeWpdb();

        $wpdb->shouldReceive('prepare')->andReturnUsing(
            static function (string $query, mixed ...$args): string {
                $i = 0;
                return (string) \preg_replace_callback(
                    '/%[sd]/',
                    static function (array $m) use (&$i, $args): string {
                        $arg = $args[$i++];
                        return $m[0] === '%d' ? (string) (int) $arg : "'" . \addslashes((string) $arg) . "'";
                    },
                    $query
                );
            }
        );

        $wpdb->shouldReceive('get_row')->andReturnUsing(
            static function (string $query) use (&$rows): ?object {
                if (\preg_match("/hash_key = '([^']*)'/", $query, $m) !== 1 || !isset($rows[$m[1]])) {
                    return null;
                }
                return (object) $rows[$m[1]];
            }
        );

        $wpdb->shouldReceive('replace')->andReturnUsing(
            static function (string $table, array $data, array $format) use (&$rows): int {
                $existed = isset($rows[$data['hash_key']]);
                $rows[$data['hash_key']] = $data;
                return $existed ? 2 : 1;
            }
        );

        $wpdb->shouldReceive('insert')->andReturnUsing(
            static function (string $table, array $data, array $format) use (&$rows): int {
                $rows[$data['hash_key']] = $data;
                return 1;
            }
        );

        $wpdb->shouldReceive('delete')->andReturnUsing(
            static function (string $table, array $where, array $format) use (&$rows): int {
                $existed = isset($rows[$where['hash_key']]);
                unset($rows[$where['hash_key']]);
                return $existed ? 1 : 0;
            }
        );

        $wpdb->shouldReceive('query')->andReturnUsing(
            static function (string $sql) use (&$rows): int {
                if (\preg_match('/^DELETE FROM \S+ WHERE expires < (\d+)$/', $sql, $m) !== 1) {
                    throw new \LogicException('Unexpected query: ' . $sql);
                }
                $deleted = 0;
                foreach ($rows as $key => $row) {
                    if ($row['expires'] < (int) $m[1]) {
                        unset($rows[$key]);
                        $deleted++;
                    }
                }
                return $deleted;
            }
        );

        return $rows;
    }

    /**
     * Stubs the option functions that the class uses (read and delete) with
     * an in-memory store and returns a reference to it. A missing option
     * reads as false, as in WordPress.
     *
     * @return array<string, mixed>
     */
    private function &fakeOptions(): array
    {
        /** @var array<string, mixed> $store */
        $store = [];
        Functions\when('get_option')->alias(static function (string $k) use (&$store): mixed {
            return $store[$k] ?? false;
        });
        Functions\when('delete_option')->alias(static function (string $k) use (&$store): bool {
            unset($store[$k]);
            return true;
        });
        return $store;
    }

    // ---------------------------------------------------------------
    // Construction: cookie already present
    // ---------------------------------------------------------------

    public function testExistingCookieDoesNotSetANewCookie(): void
    {
        Functions\expect('setcookie')->never();

        $this->withExistingCookie();
    }

    public function testExistingCookieDoesNotCheckHeadersSent(): void
    {
        // Even if headers have been sent, an existing valid cookie must not throw.
        Functions\expect('headers_sent')->never();
        $this->logger->expects($this->never())->method('warning');

        $this->withExistingCookie();
    }

    public function testExistingCookieValueIsUsedAsTheRowKey(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'mine', self::NOW + 3600);
        $rows[self::OTHER_HASH] = self::row(self::OTHER_HASH, 'not mine', self::NOW + 3600);
        Functions\expect('get_option')->never();

        $this->assertSame('mine', $this->withExistingCookie()->getCookieValue());
    }

    // ---------------------------------------------------------------
    // Construction: cookie present but invalid (client-controlled input)
    // ---------------------------------------------------------------

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function invalidCookieValuesProvider(): array
    {
        $valid = str_repeat('a', 64);

        return [
            'empty string'        => [''],
            'too short'           => [str_repeat('a', 63)],
            'too long'            => [str_repeat('a', 65)],
            'trailing newline'    => [$valid . "\n"],
            'non-hex characters'  => [str_repeat('g', 64)],
            'uppercase hex'       => [str_repeat('A', 64)],
            'path traversal'      => ['../../etc/passwd'],
            'sql-ish'             => ["' OR 1=1 --"],
            'leading whitespace'  => [' ' . substr($valid, 1)],
            'null byte'           => [substr($valid, 0, 63) . "\0"],
            'array'               => [[$valid]],
            'nested array'        => [['a' => ['b' => $valid]]],
        ];
    }

    /**
     * Adds values that can't come out of a real $_COOKIE but that
     * isValidHash() must still reject, because it takes mixed input.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function nonHashValuesProvider(): array
    {
        return self::invalidCookieValuesProvider() + [
            'null'    => [null],
            'integer' => [123],
            'boolean' => [true],
        ];
    }

    #[DataProvider('invalidCookieValuesProvider')]
    public function testInvalidCookieIsReplacedWithNewCookie(mixed $invalid): void
    {
        $_COOKIE[self::COOKIE_NAME] = $invalid;
        $expectedHash = self::hashFor('fresh');
        $expectedKey = self::optionKey($expectedHash);

        $this->headersSent(false);
        Functions\when('uniqid')->justReturn('fresh');
        $this->clock();
        $rows = &$this->fakeDb();
        Functions\expect('setcookie')
            ->once()
            ->with(self::COOKIE_NAME, $expectedHash, self::NOW + 86400, '/', '', false, true)
            ->andReturn(true);

        // The invalid client value must never be used as a row, option or transient key.
        Functions\expect('get_option')->once()->with($expectedKey)->andReturn(false);
        Functions\expect('delete_option')->once()->with($expectedKey);
        Functions\expect('delete_transient')->never();

        $cookie = $this->makeCookie();
        $cookie->getCookieValue();
        $cookie->setCookieValue('x');
        $this->assertSame([$expectedHash], array_keys($rows));

        $cookie->deleteCookieValue();
        $this->assertSame([], $rows);
    }

    #[DataProvider('invalidCookieValuesProvider')]
    public function testInvalidCookieThrowsWhenHeadersAlreadySent(mixed $invalid): void
    {
        $_COOKIE[self::COOKIE_NAME] = $invalid;
        $this->headersSent(true);
        Functions\expect('setcookie')->never();

        $this->logger->expects($this->once())->method('warning');
        $this->expectException(WordPressCookieException::class);

        $this->makeCookie();
    }

    public function testValidCookieIsAcceptedAsIs(): void
    {
        $hash = hash('sha256', 'anything');
        $_COOKIE[self::COOKIE_NAME] = $hash;

        $this->clock();
        $rows = &$this->fakeDb();
        Functions\expect('setcookie')->never();

        $this->makeCookie()->setCookieValue('v');

        $this->assertSame([$hash], array_keys($rows));
    }

    public function testOtherCookiesDoNotAffectValidation(): void
    {
        $_COOKIE['unrelated'] = 'garbage';
        $_COOKIE[self::COOKIE_NAME] = self::EXISTING_HASH;

        Functions\expect('setcookie')->never();

        $this->makeCookie();
    }

    // ---------------------------------------------------------------
    // isValidHash()
    // ---------------------------------------------------------------

    #[DataProvider('nonHashValuesProvider')]
    public function testIsValidHashRejectsMalformedValues(mixed $value): void
    {
        $this->assertFalse(WordPressCookie::isValidHash($value));
    }

    public function testIsValidHashAcceptsSha256Hex(): void
    {
        $this->assertTrue(WordPressCookie::isValidHash(hash('sha256', 'anything')));
        $this->assertTrue(WordPressCookie::isValidHash(self::EXISTING_HASH));
    }

    // ---------------------------------------------------------------
    // Construction: cookie not present
    // ---------------------------------------------------------------

    public function testNewCookieIsSetWithExpectedArguments(): void
    {
        $this->headersSent(false);
        Functions\when('time')->justReturn(1_700_000_000);
        Functions\when('uniqid')->justReturn('abc123');

        Functions\expect('setcookie')
            ->once()
            ->with(self::COOKIE_NAME, self::hashFor('abc123'), 1_700_003_600, '/shop', '', false, true)
            ->andReturn(true);

        $this->makeCookie(3600, '/shop');
    }

    public function testNewCookieUsesDefaultLifetimeAndPath(): void
    {
        $this->headersSent(false);
        Functions\when('time')->justReturn(1_000);
        $calls = &$this->recordSetcookie();

        $this->makeCookie();

        $this->assertCount(1, $calls);
        $this->assertSame(1_000 + 86400, $calls[0][2], 'Default lifetime should be 24 hours');
        $this->assertSame('/', $calls[0][3], "Default path should be '/'");
    }

    public function testNewCookieIsHttpOnlyAndNotSecure(): void
    {
        $this->headersSent(false);
        $calls = &$this->recordSetcookie();

        $this->makeCookie();

        $this->assertFalse($calls[0][5], 'secure flag');
        $this->assertTrue($calls[0][6], 'httponly flag');
    }

    public function testGeneratedHashIsFixedLengthSha256Hex(): void
    {
        $this->headersSent(false);
        $calls = &$this->recordSetcookie();

        $this->makeCookie();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $calls[0][1]);
    }

    public function testGeneratedHashDoesNotLeakHashKey(): void
    {
        $this->headersSent(false);
        $calls = &$this->recordSetcookie();

        $this->makeCookie();

        $this->assertStringNotContainsString(self::HASH_KEY, (string) $calls[0][1]);
    }

    public function testDifferentInstancesGenerateDifferentHashes(): void
    {
        $this->headersSent(false);
        $calls = &$this->recordSetcookie();

        $this->makeCookie();
        $this->makeCookie();

        $this->assertCount(2, $calls);
        $this->assertNotSame($calls[0][1], $calls[1][1]);
    }

    public function testDifferentHashKeysGenerateDifferentHashes(): void
    {
        $this->headersSent(false);
        Functions\when('uniqid')->justReturn('same');
        $calls = &$this->recordSetcookie();

        new WordPressCookie($this->logger, self::COOKIE_NAME, 'key-one');
        new WordPressCookie($this->logger, self::COOKIE_NAME, 'key-two');

        $this->assertNotSame($calls[0][1], $calls[1][1]);
    }

    public function testNewCookieChecksHeadersSentBeforeSetting(): void
    {
        Functions\expect('headers_sent')->once()->andReturn(false);
        Functions\expect('setcookie')->once()->andReturn(true);

        $this->makeCookie();
    }

    public function testConstructingACookieDoesNotTouchStorage(): void
    {
        $this->headersSent(false);
        Functions\when('setcookie')->justReturn(true);
        $wpdb = $this->makeWpdb();
        foreach (['get_row', 'replace', 'insert', 'delete', 'query'] as $method) {
            $wpdb->shouldNotReceive($method);
        }
        Functions\expect('get_option')->never();

        $this->makeCookie();
    }

    // ---------------------------------------------------------------
    // Construction: headers already sent
    // ---------------------------------------------------------------

    public function testThrowsWhenHeadersSentAndCookieMissing(): void
    {
        $this->headersSent(true);

        $this->expectException(WordPressCookieException::class);
        $this->expectExceptionMessageMatches(self::HEADERS_SENT_MESSAGE);

        $this->makeCookie();
    }

    public function testLogsWarningWhenHeadersSentAndCookieMissing(): void
    {
        $this->headersSent(true);

        $this->logger->expects($this->once())
            ->method('warning')
            ->with($this->callback(
                static fn(string $msg): bool => preg_match(self::HEADERS_SENT_MESSAGE, $msg) === 1
            ));

        try {
            $this->makeCookie();
            $this->fail('Expected WordPressCookieException');
        } catch (WordPressCookieException) {
            // expected
        }
    }

    public function testDoesNotSetCookieWhenHeadersSent(): void
    {
        $this->headersSent(true);
        Functions\expect('setcookie')->never();

        try {
            $this->makeCookie();
        } catch (WordPressCookieException) {
            // expected
        }
    }

    public function testExceptionIsARuntimeException(): void
    {
        $this->assertInstanceOf(RuntimeException::class, new WordPressCookieException('x'));
    }

    // ---------------------------------------------------------------
    // getCookieValue(): database
    // ---------------------------------------------------------------

    public function testGetCookieValueReturnsNullWhenNothingStored(): void
    {
        $this->clock();
        $this->fakeDb();
        // WordPress returns false for a missing option. Transients are no longer read.
        Functions\expect('get_option')->once()->with(self::optionKey(self::EXISTING_HASH))->andReturn(false);
        Functions\expect('get_transient')->never();

        $this->assertNull($this->withExistingCookie()->getCookieValue());
    }

    public function testGetCookieValueQueriesTableByHashKey(): void
    {
        $wpdb = $this->makeWpdb();
        $wpdb->shouldReceive('prepare')
            ->once()
            ->with(
                'SELECT hash_key, expires, value FROM ' . self::TABLE . ' WHERE hash_key = %s',
                self::EXISTING_HASH
            )
            ->andReturn('PREPARED_SELECT');
        $wpdb->shouldReceive('get_row')->once()->with('PREPARED_SELECT', OBJECT)->andReturn(null);
        Functions\when('get_option')->justReturn(false);

        $this->assertNull($this->withExistingCookie()->getCookieValue());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function storedValuesProvider(): array
    {
        return [
            'string'        => ['hello'],
            'integer'       => [123],
            'zero'          => [0],
            'empty string'  => [''],
            'null'          => [null],
            'true'          => [true],
            'false'         => [false],
            'empty array'   => [[]],
            'array'         => [['a' => 1, 'b' => [2, 3]]],
            'object'        => [(object) ['x' => 'y']],
        ];
    }

    #[DataProvider('storedValuesProvider')]
    public function testGetCookieValueReturnsValueFromDatabase(mixed $value): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, $value, self::NOW + 3600);

        // A stored row is authoritative, even when its value is null or false.
        Functions\expect('get_option')->never();
        Functions\expect('get_transient')->never();

        $this->assertEquals($value, $this->withExistingCookie()->getCookieValue());
    }

    public function testGetCookieValueDoesNotRemoveUnexpiredRow(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'fresh', self::NOW + 3600);

        $this->assertSame('fresh', $this->withExistingCookie()->getCookieValue());
        $this->assertArrayHasKey(self::EXISTING_HASH, $rows);
    }

    public function testGetCookieValueReturnsNullAndRemovesRowWhenExpired(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'old', self::NOW - 10);
        $rows[self::OTHER_HASH] = self::row(self::OTHER_HASH, 'other', self::NOW + 3600);

        // An expired row must not fall back to the legacy option storage.
        Functions\expect('get_option')->never();

        $this->assertNull($this->withExistingCookie()->getCookieValue());
        $this->assertArrayNotHasKey(self::EXISTING_HASH, $rows);
        $this->assertArrayHasKey(self::OTHER_HASH, $rows, 'Other cookies are left alone');
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function expiryBoundaryProvider(): array
    {
        return [
            'at the expiry second'  => [0, false],
            'one second before'     => [1, false],
            'one second past'       => [-1, true],
        ];
    }

    #[DataProvider('expiryBoundaryProvider')]
    public function testRowExpiryBoundary(int $secondsRemaining, bool $expectExpired): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'v', self::NOW + $secondsRemaining);
        Functions\when('get_option')->justReturn(false);

        $value = $this->withExistingCookie()->getCookieValue();

        if ($expectExpired) {
            $this->assertNull($value);
        } else {
            $this->assertSame('v', $value);
        }
    }

    public function testDatabaseRowTakesPrecedenceOverLegacyOption(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'from db', self::NOW + 3600);
        Functions\expect('get_option')->never();

        $this->assertSame('from db', $this->withExistingCookie()->getCookieValue());
    }

    public function testGetCookieValueUsesGeneratedHashForNewCookie(): void
    {
        $hash = self::hashFor('u1');

        $this->headersSent(false);
        Functions\when('uniqid')->justReturn('u1');
        Functions\when('setcookie')->justReturn(true);
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[$hash] = self::row($hash, 'value', self::NOW + 3600);

        $this->assertSame('value', $this->makeCookie()->getCookieValue());
    }

    // ---------------------------------------------------------------
    // getCookieValue(): legacy option fallback and migration
    // ---------------------------------------------------------------

    public function testLegacyOptionIsReturnedAndMigratedToDatabase(): void
    {
        $now = &$this->clock();
        $rows = &$this->fakeDb();

        $legacy = new CookieObject('legacy', 3600); // expires at NOW + 3600
        $now = self::NOW + 100;

        Functions\expect('get_option')
            ->once()
            ->with(self::optionKey(self::EXISTING_HASH))
            ->andReturn($legacy);
        Functions\when('delete_option')->justReturn(true);

        $this->assertSame('legacy', $this->withExistingCookie()->getCookieValue());

        $this->assertArrayHasKey(self::EXISTING_HASH, $rows);
        $this->assertSame('legacy', $rows[self::EXISTING_HASH]['value']);
        $this->assertSame(
            self::NOW + 3600,
            $rows[self::EXISTING_HASH]['expires'],
            'Migration keeps the original expiry instead of extending it'
        );
    }

    public function testMigratedLegacyValueIsServedFromDatabaseOnNextRead(): void
    {
        $this->clock();
        $this->fakeDb();

        // once(): the second read must not go back to the option.
        Functions\expect('get_option')->once()->andReturn(new CookieObject('legacy', 3600));
        Functions\when('delete_option')->justReturn(true);

        $cookie = $this->withExistingCookie();

        $this->assertSame('legacy', $cookie->getCookieValue());
    }

    public function testLegacyOptionWithComplexValueIsMigrated(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $value = ['a' => 1, 'b' => [2, 3]];

        Functions\when('get_option')->justReturn(new CookieObject($value, 3600));
        Functions\when('delete_option')->justReturn(true);

        $cookie = $this->withExistingCookie();

        $this->assertSame($value, $cookie->getCookieValue());
        $this->assertSame(serialize($value), $rows[self::EXISTING_HASH]['value']);
        $this->assertSame($value, $cookie->getCookieValue(), 'Reads back from the migrated row');
    }

    public function testExpiredLegacyOptionIsDeletedAndNotMigrated(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $key = self::optionKey(self::EXISTING_HASH);

        Functions\expect('get_option')->once()->with($key)->andReturn(new CookieObject('old', -10));
        Functions\expect('delete_option')->once()->with($key);
        Functions\expect('get_transient')->never();

        $this->assertNull($this->withExistingCookie()->getCookieValue());
        $this->assertSame([], $rows);
    }

    public function testUnexpiredLegacyOptionIsDeletedAfterMigration(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $options = &$this->fakeOptions();
        $key = self::optionKey(self::EXISTING_HASH);
        $options[$key] = new CookieObject('fresh', 3600);

        $this->assertSame('fresh', $this->withExistingCookie()->getCookieValue());

        $this->assertArrayHasKey(self::EXISTING_HASH, $rows, 'Value now lives in the table');
        $this->assertArrayNotHasKey($key, $options, 'The legacy option is removed once migrated');
    }

    public function testLegacyOptionIsNotDeletedWhenTheRowIsFound(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'v', self::NOW + 3600);
        Functions\expect('get_option')->never();
        Functions\expect('delete_option')->never();

        $this->withExistingCookie()->getCookieValue();
    }

    public function testLegacyTransientsAreNoLongerRead(): void
    {
        $this->clock();
        $this->fakeDb();
        Functions\when('get_option')->justReturn(false);
        Functions\expect('get_transient')->never();

        $this->assertNull($this->withExistingCookie()->getCookieValue());
    }

    // ---------------------------------------------------------------
    // setCookieValue()
    // ---------------------------------------------------------------

    public function testSetCookieValueStoresRowUnderHashKey(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();

        $this->assertTrue($this->withExistingCookie()->setCookieValue('v'));

        $this->assertSame([self::EXISTING_HASH], array_keys($rows));
        $this->assertSame(self::EXISTING_HASH, $rows[self::EXISTING_HASH]['hash_key']);
        $this->assertSame('v', $rows[self::EXISTING_HASH]['value']);
        $this->assertSame(self::NOW + 86400, $rows[self::EXISTING_HASH]['expires']);
    }

    public function testSetCookieValueWritesToPrefixedTableWithExpectedFormats(): void
    {
        $this->clock();
        $wpdb = $this->makeWpdb();
        $wpdb->shouldReceive('replace')
            ->once()
            ->with(
                self::TABLE,
                ['hash_key' => self::EXISTING_HASH, 'expires' => self::NOW + 86400, 'value' => 'x'],
                ['%s', '%d', '%s']
            )
            ->andReturn(1);
        $wpdb->shouldNotReceive('insert');

        $this->assertTrue($this->withExistingCookie()->setCookieValue('x'));
    }

    public function testSetCookieValueSerializesArraysAndObjects(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $cookie = $this->withExistingCookie();

        $cookie->setCookieValue(['k' => 'v']);
        $this->assertSame(serialize(['k' => 'v']), $rows[self::EXISTING_HASH]['value']);

        $object = (object) ['x' => 'y'];
        $cookie->setCookieValue($object);
        $this->assertSame(serialize($object), $rows[self::EXISTING_HASH]['value']);
    }

    public function testSetCookieValueDoesNotUseOptionsOrTransients(): void
    {
        $this->clock();
        $this->fakeDb();
        Functions\expect('update_option')->never();
        Functions\expect('set_transient')->never();

        $this->withExistingCookie()->setCookieValue('x');
    }

    public function testSetCookieValueReturnsTrueWhenReplaceOverwritesExistingRow(): void
    {
        $this->clock();
        $wpdb = $this->makeWpdb();
        // MySQL REPLACE reports 2 when it deletes and re-inserts a row.
        $wpdb->shouldReceive('replace')->once()->andReturn(2);
        $wpdb->shouldNotReceive('insert');

        $this->assertTrue($this->withExistingCookie()->setCookieValue('x'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function replaceFailureProvider(): array
    {
        return [
            'zero rows affected' => [0],
            'database error'     => [false],
        ];
    }

    #[DataProvider('replaceFailureProvider')]
    public function testSetCookieValueFallsBackToInsertWhenReplaceDoesNothing(int|false $replaceResult): void
    {
        $this->clock();
        $wpdb = $this->makeWpdb();
        $wpdb->shouldReceive('replace')->once()->andReturn($replaceResult);
        $wpdb->shouldReceive('insert')
            ->once()
            ->with(
                self::TABLE,
                ['hash_key' => self::EXISTING_HASH, 'expires' => self::NOW + 86400, 'value' => 'x'],
                ['%s', '%d', '%s']
            )
            ->andReturn(1);

        $this->assertTrue($this->withExistingCookie()->setCookieValue('x'));
    }

    #[DataProvider('replaceFailureProvider')]
    public function testSetCookieValueReturnsFalseWhenReplaceAndInsertBothFail(int|false $replaceResult): void
    {
        $this->clock();
        $wpdb = $this->makeWpdb();
        $wpdb->shouldReceive('replace')->once()->andReturn($replaceResult);
        $wpdb->shouldReceive('insert')->once()->andReturn(false);

        $this->assertFalse($this->withExistingCookie()->setCookieValue('x'));
    }

    public function testStoredEntryExpiresAfterConfiguredLifetime(): void
    {
        $now = &$this->clock();
        $rows = &$this->fakeDb();
        Functions\when('get_option')->justReturn(false);

        $cookie = $this->withExistingCookie(1800);
        $cookie->setCookieValue('x');
        $this->assertSame(self::NOW + 1800, $rows[self::EXISTING_HASH]['expires']);

        $now = self::NOW + 1800;
        $this->assertSame('x', $cookie->getCookieValue(), 'Not expired at the end of the lifetime');

        $now = self::NOW + 1801;
        $this->assertNull($cookie->getCookieValue(), 'Expired once the lifetime has passed');
        $this->assertArrayNotHasKey(self::EXISTING_HASH, $rows, 'The expired row is removed');
    }

    public function testStoredEntryUsesDefaultLifetime(): void
    {
        $now = &$this->clock();
        $rows = &$this->fakeDb();
        Functions\when('get_option')->justReturn(false);

        $cookie = $this->withExistingCookie();
        $cookie->setCookieValue('x');

        $now = self::NOW + 86400;
        $this->assertSame('x', $cookie->getCookieValue());

        $now = self::NOW + 86401;
        $this->assertNull($cookie->getCookieValue());
    }

    public function testSetThenGetRoundTrip(): void
    {
        $this->clock();
        $this->fakeDb();

        $cookie = $this->withExistingCookie();
        $cookie->setCookieValue('round-trip');

        $this->assertSame('round-trip', $cookie->getCookieValue());
    }

    #[DataProvider('storedValuesProvider')]
    public function testSetThenGetRoundTripPreservesValue(mixed $value): void
    {
        $this->clock();
        $this->fakeDb();
        Functions\when('get_option')->justReturn(false);

        $cookie = $this->withExistingCookie();
        $cookie->setCookieValue($value);

        $this->assertEquals($value, $cookie->getCookieValue());
    }

    public function testSetOverwritesPreviousValue(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();

        $cookie = $this->withExistingCookie();
        $cookie->setCookieValue('first');
        $cookie->setCookieValue('second');

        $this->assertSame('second', $cookie->getCookieValue());
        $this->assertCount(1, $rows);
    }

    public function testCookiesWithDifferentHashesAreIsolated(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        Functions\when('get_option')->justReturn(false);

        $_COOKIE[self::COOKIE_NAME] = self::EXISTING_HASH;
        $this->makeCookie()->setCookieValue('one');

        $_COOKIE[self::COOKIE_NAME] = self::OTHER_HASH;
        $other = $this->makeCookie();

        $this->assertNull($other->getCookieValue());
        $this->assertArrayHasKey(self::EXISTING_HASH, $rows);
        $this->assertArrayNotHasKey(self::OTHER_HASH, $rows);
    }

    // ---------------------------------------------------------------
    // deleteCookieValue()
    // ---------------------------------------------------------------

    public function testDeleteCookieValueRemovesRowAndLegacyOption(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows[self::EXISTING_HASH] = self::row(self::EXISTING_HASH, 'v', self::NOW + 3600);
        $rows[self::OTHER_HASH] = self::row(self::OTHER_HASH, 'other', self::NOW + 3600);

        Functions\expect('delete_option')->once()->with(self::optionKey(self::EXISTING_HASH));
        Functions\expect('delete_transient')->never();

        $this->withExistingCookie()->deleteCookieValue();

        $this->assertSame([self::OTHER_HASH], array_keys($rows), 'Only this cookie\'s row is removed');
    }

    public function testDeleteCookieValueDeletesRowByHashKeyWithStringFormat(): void
    {
        $wpdb = $this->makeWpdb();
        $wpdb->shouldReceive('delete')
            ->once()
            ->with(self::TABLE, ['hash_key' => self::EXISTING_HASH], ['%s']);
        Functions\when('delete_option')->justReturn(true);

        $this->withExistingCookie()->deleteCookieValue();
    }

    public function testDeleteWhenNothingIsStoredDoesNotFail(): void
    {
        $this->fakeDb();
        Functions\when('delete_option')->justReturn(false);

        $this->withExistingCookie()->deleteCookieValue();

        $this->addToAssertionCount(1);
    }

    public function testValueIsGoneAfterDelete(): void
    {
        $this->clock();
        $this->fakeDb();
        $this->fakeOptions();

        $cookie = $this->withExistingCookie();
        $cookie->setCookieValue('temp');
        $cookie->deleteCookieValue();

        $this->assertNull($cookie->getCookieValue());
    }

    public function testDeleteRemovesUnmigratedLegacyOption(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $options = &$this->fakeOptions();
        $key = self::optionKey(self::EXISTING_HASH);
        $options[$key] = new CookieObject('legacy', 3600);

        $cookie = $this->withExistingCookie();
        $cookie->deleteCookieValue();

        $this->assertArrayNotHasKey($key, $options);
        $this->assertSame([], $rows);
        $this->assertNull($cookie->getCookieValue(), 'The legacy value must not be migrated back');
    }

    public function testDeleteAfterMigrationRemovesTheMigratedRow(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $options = &$this->fakeOptions();
        $options[self::optionKey(self::EXISTING_HASH)] = new CookieObject('legacy', 3600);

        $cookie = $this->withExistingCookie();
        $this->assertSame('legacy', $cookie->getCookieValue());
        $this->assertArrayHasKey(self::EXISTING_HASH, $rows);

        $cookie->deleteCookieValue();

        $this->assertSame([], $rows);
        $this->assertNull($cookie->getCookieValue());
    }

    public function testDeleteDoesNotUseTransients(): void
    {
        $this->fakeDb();
        Functions\when('delete_option')->justReturn(true);
        Functions\expect('delete_transient')->never();

        $this->withExistingCookie()->deleteCookieValue();
    }

    public function testDeleteDoesNotTouchHttpCookie(): void
    {
        $this->fakeDb();
        Functions\expect('setcookie')->never();
        Functions\when('delete_option')->justReturn(true);

        $this->withExistingCookie()->deleteCookieValue();
    }

    // ---------------------------------------------------------------
    // deleteExpiredCookies()
    // ---------------------------------------------------------------

    public function testDeleteExpiredCookiesRemovesOnlyExpiredRows(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows['expired'] = self::row('expired', 'a', self::NOW - 1);
        $rows['long-expired'] = self::row('long-expired', 'b', self::NOW - 86400);
        $rows['boundary'] = self::row('boundary', 'c', self::NOW);
        $rows['live'] = self::row('live', 'd', self::NOW + 1);

        $deleted = WordPressCookie::deleteExpiredCookies();

        $this->assertSame(2, $deleted);
        $this->assertSame(['boundary', 'live'], array_keys($rows), 'A row expiring this second is kept');
    }

    public function testDeleteExpiredCookiesReturnsZeroWhenNothingExpired(): void
    {
        $this->clock();
        $rows = &$this->fakeDb();
        $rows['live'] = self::row('live', 'd', self::NOW + 60);

        $this->assertSame(0, WordPressCookie::deleteExpiredCookies());
        $this->assertCount(1, $rows);
    }

    public function testDeleteExpiredCookiesIssuesPreparedDeleteAgainstPrefixedTable(): void
    {
        $this->clock();
        $wpdb = $this->makeWpdb();
        $wpdb->shouldReceive('prepare')
            ->once()
            ->with('DELETE FROM ' . self::TABLE . ' WHERE expires < %d', self::NOW)
            ->andReturn('PREPARED_DELETE');
        $wpdb->shouldReceive('query')->once()->with('PREPARED_DELETE')->andReturn(3);

        $this->assertSame(3, WordPressCookie::deleteExpiredCookies());
    }
}
