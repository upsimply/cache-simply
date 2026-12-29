<?php

declare(strict_types=1);

namespace ValkeySimply\Tests;

use Redis;
use ValkeySimply\AccountLimit;
use ValkeySimply\Api;
use ValkeySimply\Client;
use ValkeySimply\Codec;
use ValkeySimply\Config;
use ValkeySimply\Connection;
use ValkeySimply\Env;
use ValkeySimply\Formatter;
use ValkeySimply\Serialized;
use ValkeySimply\Session;
use ValkeySimply\SignOnThrottle;
use ValkeySimply\TokenStore;
use ValkeySimply\Transfer;
use ValkeySimply\UserError;
use RuntimeException;

/**
 * Everything that needs no Redis.
 */
final class UnitTest extends TestCase
{
    public function testCodecRoundTripsBinaryAndText(): void
    {
        $binary = "\x00\xff\xfe key";

        self::assertSame('plain', Codec::encode('plain'));
        self::assertSame(['$b64' => base64_encode($binary)], Codec::encode($binary));
        self::assertSame($binary, Codec::decode(Codec::encode($binary)));
        self::assertSame($binary, Codec::fromId(Codec::id($binary)));
        self::assertSame('a\xffb', Codec::display("a\xffb"));
        self::assertSame('ünï', Codec::display('ünï'));
    }

    public function testCodecRejectsMalformedReferences(): void
    {
        self::assertThrows(UserError::class, fn () => Codec::fromId('not/valid'));
        self::assertThrows(UserError::class, fn () => Codec::fromId(''));
        self::assertThrows(UserError::class, fn () => Codec::decode(['$b64' => '***']));
        self::assertThrows(UserError::class, fn () => Codec::decode(['nope']));
    }

    public function testEnvParsesTheCommonDotenvSubset(): void
    {
        $parsed = Env::parse(<<<'ENV'
            # comment
            export VALKEY_SIMPLY_TITLE="My \"Redis\""
            VALKEY_SIMPLY_HOST=10.0.0.1 # inline comment
            VALKEY_SIMPLY_PANEL_URL='https://panel.test/#hash'
            VALKEY_SIMPLY_SOCKET=
            not a line
            ENV);

        self::assertSame('My "Redis"', $parsed['VALKEY_SIMPLY_TITLE']);
        self::assertSame('10.0.0.1', $parsed['VALKEY_SIMPLY_HOST']);
        self::assertSame('https://panel.test/#hash', $parsed['VALKEY_SIMPLY_PANEL_URL']);
        self::assertSame('', $parsed['VALKEY_SIMPLY_SOCKET']);
    }

    public function testRealEnvironmentWinsOverDotenvAndEmptyMeansDefault(): void
    {
        $dir = self::tempDir();
        file_put_contents($dir.'/.env', "VALKEY_SIMPLY_PORT=7000\nVALKEY_SIMPLY_HOST=file-host\nVALKEY_SIMPLY_TOKEN_DIR=\nVALKEY_SIMPLY_SESSION_SECURE=false\n");

        $overrides = Env::overrides($dir.'/.env', ['VALKEY_SIMPLY_HOST' => 'env-host']);
        $config = Config::fromArray($dir, $overrides);

        self::assertSame('env-host', $config->get('redis.host'));
        self::assertSame(7000, $config->get('redis.port'));
        self::assertSame(false, $config->get('session.secure'));
        self::assertSame($dir.'/storage/sso-tokens', $config->get('sso.token_dir'));
    }

    public function testVariablesAreStillReadUnderTheirRedisSimplyNames(): void
    {
        $dir = self::tempDir();
        file_put_contents($dir.'/.env', "REDIS_SIMPLY_PORT=7000\nREDIS_SIMPLY_HOST=old-file-host\nVALKEY_SIMPLY_HOST=file-host\nVALKEY_SIMPLY_TITLE=From file\n");

        $config = Config::fromArray($dir, Env::overrides($dir.'/.env', []));

        self::assertSame(7000, $config->get('redis.port'));
        self::assertSame('file-host', $config->get('redis.host'));

        // An old name in the real environment still wins over .env.
        $config = Config::fromArray($dir, Env::overrides($dir.'/.env', ['REDIS_SIMPLY_TITLE' => 'From env']));

        self::assertSame('From env', $config->get('title'));
        self::assertSame(realpath($dir), Env::home('/app', ['REDIS_SIMPLY_HOME' => $dir]));
    }

    public function testHomeComesFromTheRealEnvironmentOnly(): void
    {
        $dir = self::tempDir();

        self::assertSame('/app', Env::home('/app', []));
        self::assertSame('/app', Env::home('/app', ['VALKEY_SIMPLY_HOME' => ' ']));
        self::assertSame(realpath($dir), Env::home('/app', ['VALKEY_SIMPLY_HOME' => $dir.'/']));
        self::assertThrows(RuntimeException::class, fn () => Env::home('/app', ['VALKEY_SIMPLY_HOME' => $dir.'/missing']), 'not a directory');

        file_put_contents($dir.'/.env', "VALKEY_SIMPLY_TITLE=From home\n");
        $config = Config::fromArray($dir, Env::overrides($dir.'/.env', []));

        self::assertSame('From home', $config->get('title'));
        self::assertSame($dir.'/storage/sessions', $config->get('session.save_path'));
    }

    public function testTokenIsSpentOnFirstUse(): void
    {
        $dir = self::tempDir();
        $token = bin2hex(random_bytes(32));
        file_put_contents($dir.'/'.$token, json_encode(['target' => 'h42', 'user' => 'panel', 'password' => 'secret', 'db' => 2, 'label' => 'Acme']));

        $store = new TokenStore($dir, 60);
        $grant = $store->consume($token);

        self::assertSame(['target' => 'h42', 'user' => 'panel', 'password' => 'secret', 'db' => 2, 'prefix' => null, 'label' => 'Acme', 'account' => null], $grant);
        self::assertThrows(UserError::class, fn () => $store->consume($token), 'already been used');
        self::assertSame([], glob($dir.'/*'));
    }

    public function testABoundTokenIsSpentOnlyByTheBrowserHoldingItsProof(): void
    {
        $dir = self::tempDir();
        $proof = bin2hex(random_bytes(32));
        $issue = static function (array $payload) use ($dir): string {
            $token = bin2hex(random_bytes(32));
            file_put_contents($dir.'/'.$token, json_encode(['target' => 'h42', ...$payload]));

            return $token;
        };

        $store = new TokenStore($dir, 60);

        self::assertSame('h42', $store->consume($issue(['binding' => TokenStore::binding($proof)]), $proof)['target']);

        // Someone else's link, opened in a browser without the proof, or with another one.
        $foreign = $issue(['binding' => TokenStore::binding($proof)]);
        self::assertThrows(UserError::class, fn () => $store->consume($foreign), 'another browser');
        self::assertThrows(UserError::class, fn () => $store->consume($foreign, $proof), 'already been used');
        self::assertThrows(UserError::class, fn () => $store->consume($issue(['binding' => TokenStore::binding($proof)]), bin2hex(random_bytes(32))), 'another browser');
        self::assertThrows(UserError::class, fn () => $store->consume($issue(['binding' => ['x']]), $proof), 'another browser');

        // Unbound tokens work until binding is required.
        self::assertSame('h42', $store->consume($issue([]))['target']);
        self::assertThrows(UserError::class, fn () => (new TokenStore($dir, 60, true))->consume($issue([]), $proof), 'not issued to a browser');
        self::assertSame([], glob($dir.'/*'));
    }

    public function testSessionKeepsThePasswordEncryptedUnderTheCookieKey(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]));

        $session->signIn(['target' => 'h42', 'user' => 'panel', 'password' => 'hunter2', 'db' => 3, 'prefix' => null, 'label' => 'Acme']);

        self::assertSame(null, $_SESSION['grant']['password']);
        self::assertTrue(! str_contains(serialize($_SESSION), 'hunter2'), 'The password must not be stored in the session in the clear.');
        self::assertSame('hunter2', $session->grant()['password'] ?? null);
        self::assertSame(5, $session->grant('5')['db'] ?? null);
        self::assertThrows(UserError::class, fn () => $session->grant('99'), 'Unknown database');

        // Without the key cookie, the session is worthless.
        unset($_COOKIE['ValkeySimplySessionKey']);
        self::assertSame(null, $session->grant());

        session_write_close();
    }

    public function testEachAccountKeepsItsOwnSessionWhereTheInstanceServesMany(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false, 'slots' => true]]);
        $grant = fn (string $label, string $target): array => ['target' => $target, 'user' => 'default', 'password' => 'secret-'.$label, 'db' => 0, 'prefix' => null, 'label' => $label];

        $acme = Session::slotFor($grant('Acme', 'aaaa'));
        $globex = Session::slotFor($grant('Globex', 'bbbb'));

        self::assertTrue(preg_match('/^[a-f0-9]{16}$/', $acme) === 1);
        self::assertTrue($acme !== $globex, 'Two accounts must not share a slot.');
        self::assertSame($acme, Session::slotFor($grant('Acme', 'cccc')), 'The same account opened again takes its earlier slot.');

        (new Session($config, $acme))->signIn($grant('Acme', 'aaaa'));
        session_write_close();
        $_COOKIE['ValkeySimplySession-'.$acme] = session_id();

        // One process stands in for two requests here, and PHP would carry
        // the first request's session id into the second.
        session_id(session_create_id());

        (new Session($config, $globex))->signIn($grant('Globex', 'bbbb'));
        session_write_close();
        $_COOKIE['ValkeySimplySession-'.$globex] = session_id();

        self::assertTrue(isset($_COOKIE['ValkeySimplySession-'.$acme], $_COOKIE['ValkeySimplySessionKey-'.$acme]));
        self::assertTrue(isset($_COOKIE['ValkeySimplySession-'.$globex], $_COOKIE['ValkeySimplySessionKey-'.$globex]));

        // Each path reads its own session, and a path with no slot reads none.
        foreach ([[$acme, 'aaaa', 'secret-Acme'], [$globex, 'bbbb', 'secret-Globex']] as [$slot, $target, $password]) {
            $_SERVER['REQUEST_URI'] = '/s/'.$slot.'/api.php';
            $_SESSION = [];
            session_id($_COOKIE['ValkeySimplySession-'.$slot]);
            $session = Session::forRequest($config);

            self::assertSame($slot, $session->slot());
            self::assertSame($target, $session->grant()['target'] ?? null);
            self::assertSame($password, $session->grant()['password'] ?? null);
            session_write_close();
        }

        // A request outside any slot belongs to no session, even with both
        // accounts' cookies in the browser.
        $_SERVER['REQUEST_URI'] = '/api.php';
        $_SESSION = [];
        self::assertSame(null, Session::forRequest($config)->slot());
        self::assertSame(null, Session::forRequest($config)->grant());

        $_SERVER['REQUEST_URI'] = '/s/'.$acme.'/';
        self::assertSame(null, Session::forRequest(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]))->slot());

        unset($_SERVER['REQUEST_URI']);
        session_name('ValkeySimplySession');
    }

    public function testATokenCarriesItsAccountAndAMalformedOneIsRefused(): void
    {
        $dir = self::tempDir();
        $store = new TokenStore($dir, 60);
        $issue = function (mixed $account) use ($dir): string {
            $token = bin2hex(random_bytes(32));
            file_put_contents($dir.'/'.$token, json_encode(['target' => 'h42', 'label' => 'Acme', 'account' => $account]));

            return $token;
        };

        self::assertSame('hosting-42', $store->consume($issue('hosting-42'))['account']);
        self::assertSame('a.b_C-9', $store->consume($issue('a.b_C-9'))['account']);
        self::assertSame(null, $store->consume($issue(null))['account'], 'A token without an account is still good.');

        foreach (['', 'a b', '../x', "42\n", str_repeat('a', 65), 42, ['42'], true] as $account) {
            self::assertThrows(UserError::class, fn () => $store->consume($issue($account)), 'Invalid sign-on link.');
        }

        self::assertSame([], glob($dir.'/*'));
    }

    public function testTheAccountAloneDecidesTheSlotWhereTheGrantNamesOne(): void
    {
        $grant = fn (?string $account, string $label, string $user = 'default'): array => ['target' => 't', 'user' => $user, 'label' => $label, 'account' => $account];

        // The panel sends one user for every account, and the label is the
        // customer's to choose: two accounts may well share both.
        self::assertTrue(Session::slotFor($grant('41', 'Shop')) !== Session::slotFor($grant('42', 'Shop')), 'Two accounts with one label must not share a slot.');
        self::assertSame(Session::slotFor($grant('42', 'Shop')), Session::slotFor($grant('42', 'Renamed', 'other')), 'A renamed account keeps its slot.');
        self::assertTrue(preg_match('/^[a-f0-9]{16}$/', Session::slotFor($grant('42', 'Shop'))) === 1);

        // Without an account the user and the label decide, as before.
        self::assertSame(substr(hash('sha256', "default\nShop"), 0, 16), Session::slotFor($grant(null, 'Shop')));
        self::assertSame(Session::slotFor(['user' => 'default', 'label' => 'Shop']), Session::slotFor($grant(null, 'Shop')));
        self::assertTrue(Session::slotFor($grant(null, 'Shop')) !== Session::slotFor($grant('Shop', 'Shop')));
        self::assertTrue(Session::slotFor(['user' => 'account', 'label' => '42']) !== Session::slotFor($grant('42', 'Shop')));

        // The limit follows: the account alone, whatever the target.
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir]]));

        self::assertSame($session->account($grant('42', 'Shop')), $session->account([...$grant('42', 'Renamed'), 'target' => 'elsewhere']));
        self::assertTrue($session->account($grant('41', 'Shop')) !== $session->account($grant('42', 'Shop')));
        self::assertTrue($session->account($grant(null, 'Shop')) !== $session->account([...$grant(null, 'Shop'), 'target' => 'elsewhere']));
    }

    public function testTheAccountIsKeptInTheSession(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]));

        $session->signIn(['target' => 'h42', 'user' => null, 'password' => null, 'db' => 0, 'prefix' => null, 'label' => 'Acme', 'account' => '42']);
        self::assertSame('42', $session->grant()['account'] ?? null);

        // A session from before grants named an account reads as having none.
        unset($_SESSION['grant']['account']);
        self::assertTrue(array_key_exists('account', $session->grant() ?? []));
        self::assertSame(null, $session->grant()['account']);

        $session->signOut();
    }

    public function testASessionEndsOnceItsSocketIsGoneWhereTheInstanceServesMany(): void
    {
        $dir = self::tempDir();
        $connection = new Connection(Config::fromArray($dir, ['redis' => ['socket' => $dir.'/{target}/valkey.sock'], 'session' => ['slots' => true]]));

        try {
            $connection->open(['target' => 'gone', 'user' => null, 'password' => null, 'db' => 0]);
            self::assertTrue(false, 'A session without its socket must not connect.');
        } catch (UserError $e) {
            self::assertSame(401, $e->status);
            self::assertTrue(str_contains($e->getMessage(), 'Your session has ended.'));
        }
    }

    public function testAVisitorWithoutASessionCookieLeavesNoSessionFile(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]));

        self::assertSame(null, $session->grant());
        $session->signOut();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], glob($dir.'/*'));

        $session->signIn(['target' => 'h42', 'user' => null, 'password' => null, 'db' => 0, 'prefix' => null, 'label' => 'Acme']);
        session_write_close();

        self::assertSame(1, count(glob($dir.'/sess_*') ?: []));
        self::assertSame('1', ini_get('session.gc_probability'), 'Expired session files must be collected by PHP itself.');
    }

    public function testAnAccountIsHeldToSoManyRequestsOfAKindAtOnce(): void
    {
        $dir = self::tempDir().'/locks';
        $requests = [new AccountLimit($dir), new AccountLimit($dir), new AccountLimit($dir)];

        self::assertTrue($requests[0]->acquire('acct-one', AccountLimit::REQUESTS, 2));
        self::assertTrue($requests[1]->acquire('acct-one', AccountLimit::REQUESTS, 2));
        self::assertTrue(! $requests[2]->acquire('acct-one', AccountLimit::REQUESTS, 2), 'A third request of the account must be refused.');

        // Another kind of request, and another account, have places of their own.
        self::assertTrue($requests[2]->acquire('acct-one', AccountLimit::EXPORTS, 1));
        self::assertTrue($requests[2]->acquire('acct-two', AccountLimit::EXPORTS, 1));
        self::assertTrue(! (new AccountLimit($dir))->acquire('acct-one', AccountLimit::EXPORTS, 1), 'A second export of the same account must be refused.');

        // A request that ended has given its place back.
        $requests[2]->release();
        self::assertTrue((new AccountLimit($dir))->acquire('acct-one', AccountLimit::EXPORTS, 1));

        // 0 switches a limit off, and leaves no file behind.
        $off = self::tempDir().'/off';
        self::assertTrue((new AccountLimit($off))->acquire('acct-one', AccountLimit::REQUESTS, 0));
        self::assertTrue(! is_dir($off));

        // Where the directory cannot be used, nothing is held back.
        $file = self::tempDir().'/file';
        touch($file);
        self::assertTrue((new AccountLimit($file.'/locks'))->acquire('acct-one', AccountLimit::EXPORTS, 1));
        self::assertTrue((new AccountLimit($file.'/locks'))->acquire('acct-one', AccountLimit::EXPORTS, 1));
    }

    public function testTheApiTurnsARequestAwayWhileTheAccountsPlacesAreTaken(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, [
            'session' => ['save_path' => $dir.'/sessions', 'secure' => false],
            'limits' => ['concurrent_requests' => 1],
        ]);
        mkdir($dir.'/sessions');

        $grant = ['target' => 'h42', 'user' => null, 'password' => null, 'db' => 0, 'prefix' => null, 'label' => 'Acme'];
        $session = new Session($config);
        $session->signIn($grant);
        // What the browser sends back on every later request.
        $_COOKIE[session_name()] = session_id();
        $api = new Api($config, $session, new Connection($config));

        $other = new AccountLimit($dir.'/storage/locks');
        self::assertTrue($other->acquire($session->account($grant), AccountLimit::REQUESTS, 1));

        $error = self::assertThrows(UserError::class, fn () => $api->handle('GET', 'session', [], []), 'busy with your other requests');
        self::assertSame([429, 1], [$error->status, $error->retryAfter]);

        // A request that ended has given its place back, its own included.
        $other->release();
        self::assertSame('Acme', $api->handle('GET', 'session', [], [])['label']);
        self::assertSame('Acme', $api->handle('GET', 'session', [], [])['label']);

        session_write_close();
        unset($_COOKIE[session_name()]);
    }

    public function testLockFilesAreNamedByAHashAndThoseLeftUnusedAreRemoved(): void
    {
        $dir = self::tempDir().'/locks';
        $held = new AccountLimit($dir);
        $ended = new AccountLimit($dir);

        self::assertTrue($held->acquire('../../etc/passwd', AccountLimit::EXPORTS, 1));
        self::assertTrue($ended->acquire('acct-two', AccountLimit::EXPORTS, 1));
        $ended->release();

        // What an export of a target left behind before places were the account's.
        touch($dir.'/h42.lock', time() - 2 * 86400);

        $files = array_values(array_diff(glob($dir.'/*') ?: [], [$dir.'/h42.lock']));
        self::assertSame(2, count($files));

        foreach ($files as $file) {
            self::assertTrue(preg_match('/^[a-f0-9]{32}\.[0-9]+$/', basename($file)) === 1, basename($file));
        }

        // Nothing is removed within the day, and never a file a request holds.
        $ended->prune();
        self::assertSame(2, count(glob($dir.'/*') ?: []));

        $ended->prune(time() + 2 * 86400);
        self::assertSame(1, count(glob($dir.'/*') ?: []));
        self::assertTrue(! (new AccountLimit($dir))->acquire('../../etc/passwd', AccountLimit::EXPORTS, 1));
    }

    public function testAnAccountIsItsSlotWhereTheInstanceServesManyAndItsTargetToo(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['session' => ['save_path' => $dir]]);
        $grant = ['target' => 'h42', 'user' => null, 'label' => 'Acme'];
        $session = new Session($config);

        // One instance per server: the target is the instance's lasting name.
        self::assertTrue(preg_match('/^[a-f0-9]{16}$/', $session->account($grant)) === 1);
        self::assertSame($session->account($grant), $session->account($grant));
        self::assertTrue($session->account($grant) !== $session->account([...$grant, 'target' => 'h43']));

        // A session per account: the target is new for every sign-on, and
        // the account is the slot whatever it is.
        $slot = Session::slotFor($grant);
        self::assertSame($slot, (new Session($config, $slot))->account($grant));
        self::assertSame($slot, (new Session($config, $slot))->account([...$grant, 'target' => 'a-later-sign-on']));
    }

    public function testAnExportPastItsTimeEndsWhereItGotToAndSaysSo(): void
    {
        // The deadline is looked at before each key, so none is read here.
        $transfer = new Transfer(new Client(new Redis));
        $export = static function (string $format, ?float $deadline) use ($transfer): string {
            $out = '';
            $transfer->export($deadline === null ? [] : ['a', 'b'], $format, 0, static function (string $chunk) use (&$out): void {
                $out .= $chunk;
            }, $deadline);

            return $out;
        };

        $json = json_decode($export('json', microtime(true) - 1), true);
        self::assertSame(['format' => 'valkey-simply', 'keys' => [], 'incomplete' => true], ['format' => $json['format'], 'keys' => $json['keys'], 'incomplete' => $json['incomplete']]);
        self::assertTrue(str_contains($export('redis', microtime(true) - 1), "\n# EXPORT INCOMPLETE: stopped at its time limit after 0 keys."));

        self::assertTrue(! array_key_exists('incomplete', json_decode($export('json', null), true)));
        self::assertTrue(! str_contains($export('redis', null), 'INCOMPLETE'));
    }

    public function testSecureSessionCookiesCannotBeSetFromASiblingSubdomain(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => true]]));

        $session->signIn(['target' => 'h42', 'user' => null, 'password' => 'hunter2', 'db' => 0, 'prefix' => null, 'label' => 'Acme']);

        self::assertSame('__Host-ValkeySimplySession', session_name());
        self::assertTrue(isset($_COOKIE['__Host-ValkeySimplySessionKey']));
        self::assertSame('', session_get_cookie_params()['domain']);

        session_write_close();
        session_name('ValkeySimplySession');
    }

    public function testSignOnStartsWithAProofOnlyThisBrowserHolds(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]));

        self::assertSame(null, $session->signOnProof());

        $binding = $session->startSignOn();
        $proof = $session->signOnProof();

        self::assertTrue($proof !== null && TokenStore::binding($proof) === $binding);

        $_COOKIE['ValkeySimplySessionSignOn'] = 'not a proof';
        self::assertSame(null, $session->signOnProof());
        unset($_COOKIE['ValkeySimplySessionSignOn']);
    }

    public function testAnAddressWhoseSignOnsKeepFailingIsTurnedAwayForTheWindow(): void
    {
        $dir = self::tempDir().'/throttle';
        $throttle = new SignOnThrottle($dir, 3, 300);
        $now = 1_800_000_000;

        self::assertSame(null, $throttle->retryAfter('203.0.113.7', $now));

        $throttle->hit('203.0.113.7', $now);
        $throttle->hit('203.0.113.7', $now + 10);
        self::assertSame(null, $throttle->retryAfter('203.0.113.7', $now + 10));

        $throttle->hit('203.0.113.7', $now + 20);
        self::assertSame(280, $throttle->retryAfter('203.0.113.7', $now + 20));

        // Another address is not held back for it.
        self::assertSame(null, $throttle->retryAfter('203.0.113.8', $now + 20));

        // Free again once the oldest failure has aged out, and held again by
        // the next one while the other two still count.
        self::assertSame(null, $throttle->retryAfter('203.0.113.7', $now + 300));
        $throttle->hit('203.0.113.7', $now + 300);
        self::assertSame(10, $throttle->retryAfter('203.0.113.7', $now + 300));

        // Records nobody has added to within the window are removed.
        touch($dir.'/'.SignOnThrottle::key('203.0.113.7'), $now);
        $throttle->prune($now + 301);
        self::assertSame([], glob($dir.'/*'));
    }

    public function testAnIpv6ClientIsCountedByItsNetworkAndTheLimiterCanBeOff(): void
    {
        $dir = self::tempDir().'/throttle';
        $throttle = new SignOnThrottle($dir, 1, 60);

        $throttle->hit('2001:db8:1:2::1', 1_800_000_000);

        self::assertTrue($throttle->retryAfter('2001:db8:1:2:ffff::9', 1_800_000_000) !== null, 'One /64 must not get a fresh allowance per address.');
        self::assertSame(null, $throttle->retryAfter('2001:db8:1:3::1', 1_800_000_000));
        self::assertTrue(preg_match('/^[a-f0-9]{64}$/', SignOnThrottle::key('../../etc/passwd')) === 1);

        $off = new SignOnThrottle(self::tempDir().'/off', 0, 60);
        $off->hit('203.0.113.7');
        self::assertSame(null, $off->retryAfter('203.0.113.7'));
        self::assertTrue(! is_dir(dirname($dir).'/off') || glob(dirname($dir).'/off/*') === []);
    }

    public function testAnIpv4AddressWrittenAsIpv6IsThatIpv4Address(): void
    {
        self::assertSame(SignOnThrottle::key('192.0.2.1'), SignOnThrottle::key('::ffff:192.0.2.1'));
        self::assertSame(SignOnThrottle::key('192.0.2.1'), SignOnThrottle::key('::ffff:c000:201'));
        self::assertTrue(SignOnThrottle::key('::ffff:192.0.2.1') !== SignOnThrottle::key('::ffff:203.0.113.99'), 'Two IPv4 addresses must not be counted as one network.');
        self::assertTrue(SignOnThrottle::key('::ffff:192.0.2.1') !== SignOnThrottle::key('::1'));

        $throttle = new SignOnThrottle(self::tempDir().'/throttle', 1, 60);
        $throttle->hit('::ffff:192.0.2.1', 1_800_000_000);

        self::assertTrue($throttle->retryAfter('192.0.2.1', 1_800_000_000) !== null);
        self::assertSame(null, $throttle->retryAfter('::ffff:203.0.113.99', 1_800_000_000));
        self::assertSame(null, $throttle->retryAfter('::1', 1_800_000_000));
    }

    public function testARequestAnotherSiteMadeTheBrowserSendIsToldFromANavigation(): void
    {
        // An image or a fetch on someone else's page.
        self::assertTrue(SignOnThrottle::foreignSubrequest('cross-site', 'no-cors'));
        self::assertTrue(SignOnThrottle::foreignSubrequest('cross-site', 'cors'));
        self::assertTrue(SignOnThrottle::foreignSubrequest('Cross-Site', null));

        // Coming from the panel, the address bar, this site, or an old browser.
        self::assertTrue(! SignOnThrottle::foreignSubrequest('cross-site', 'navigate'));
        self::assertTrue(! SignOnThrottle::foreignSubrequest('none', 'navigate'));
        self::assertTrue(! SignOnThrottle::foreignSubrequest('same-origin', 'cors'));
        self::assertTrue(! SignOnThrottle::foreignSubrequest('same-site', 'no-cors'));
        self::assertTrue(! SignOnThrottle::foreignSubrequest(null, null));
        self::assertTrue(! SignOnThrottle::foreignSubrequest(['cross-site'], 'no-cors'));
    }

    public function testOnlyOneSignOnInSoManySweepsTheDirectories(): void
    {
        self::assertTrue(SignOnThrottle::sweepDue(20, 1));

        foreach (range(2, 20) as $roll) {
            self::assertTrue(! SignOnThrottle::sweepDue(20, $roll));
        }

        self::assertTrue(SignOnThrottle::sweepDue(1));
        self::assertTrue(SignOnThrottle::sweepDue(0));

        $swept = 0;

        for ($i = 0; $i < 2000; $i++) {
            $swept += (int) SignOnThrottle::sweepDue();
        }

        self::assertTrue($swept > 0 && $swept < 400, 'Swept '.$swept.' times in 2000.');
    }

    public function testATokenIsWellFormedByItsShapeAlone(): void
    {
        self::assertTrue(TokenStore::wellFormed(str_repeat('a', 32)));
        self::assertTrue(TokenStore::wellFormed(bin2hex(random_bytes(64))));

        foreach (['', 'abc', str_repeat('a', 31), str_repeat('a', 129), str_repeat('g', 64), str_repeat('A', 64), '../'.str_repeat('a', 40), str_repeat('a', 64)."\n"] as $token) {
            self::assertTrue(! TokenStore::wellFormed($token), 'Not a token: '.json_encode($token));
        }
    }

    public function testAConnectionFailsWhenThePasswordOrTheDatabaseIsNotAccepted(): void
    {
        $connection = new Connection($this->redisConfig());
        $target = $this->redisTarget();
        $grant = ['target' => 'test', 'user' => null, 'password' => null, 'db' => $target['db']];

        self::assertTrue($connection->open($grant)->ping() !== false);

        // The server answers an error, which must not leave a session
        // working in database 0.
        $e = self::assertThrows(UserError::class, fn () => $connection->open([...$grant, 'db' => 99999]), 'Could not connect to Redis');
        self::assertSame(503, $e->status);

        $e = self::assertThrows(UserError::class, fn () => $connection->open([...$grant, 'user' => 'nobody-'.bin2hex(random_bytes(4)), 'password' => 'wrong']), 'Could not connect to Redis');
        self::assertSame(503, $e->status);
    }

    public function testExpiredTokenIsRejectedAndRemoved(): void
    {
        $dir = self::tempDir();
        $token = bin2hex(random_bytes(32));
        file_put_contents($dir.'/'.$token, json_encode(['target' => 'h1']));
        touch($dir.'/'.$token, time() - 120);

        self::assertThrows(UserError::class, fn () => (new TokenStore($dir, 60))->consume($token), 'expired');
        self::assertSame([], glob($dir.'/*'));
    }

    public function testTokenCannotNameATargetOutsideTheSocketDirectory(): void
    {
        $dir = self::tempDir();

        foreach (['../../etc/passwd', 'a/b', '', 'x y'] as $target) {
            $token = bin2hex(random_bytes(32));
            file_put_contents($dir.'/'.$token, json_encode(['target' => $target]));

            self::assertThrows(UserError::class, fn () => (new TokenStore($dir, 60))->consume($token));
        }

        self::assertThrows(UserError::class, fn () => (new TokenStore($dir, 60))->consume('../'.str_repeat('a', 40)));
    }

    public function testSocketPathIsBuiltFromTheTemplate(): void
    {
        $connection = new Connection(Config::fromArray(__DIR__, ['redis' => ['socket' => '/run/valkey-simply/{target}.sock']]));

        self::assertSame('/run/valkey-simply/h7.sock', $connection->socketFor('h7'));
        self::assertThrows(UserError::class, fn () => $connection->socketFor('../h7'));
        self::assertSame(null, (new Connection(Config::fromArray(__DIR__, [])))->socketFor('h7'));
    }

    public function testFormatterRecognisesJsonAndSerializedPhpWithoutInstantiatingClasses(): void
    {
        $formatter = new Formatter;

        self::assertSame('json', $formatter->describe('{"a":1}')['format']);
        self::assertSame('text', $formatter->describe('{not json')['format']);
        self::assertSame('binary', $formatter->describe("\xff\x00")['format']);

        $serialized = serialize(['user' => new \ArrayObject(['x' => 1]), 'n' => 5]);
        $described = $formatter->describe($serialized);

        self::assertSame('serialized', $described['format']);
        self::assertTrue(str_contains((string) $described['pretty'], '"__class": "ArrayObject"'));
        self::assertSame('text', (new Formatter(false))->describe($serialized)['format']);

        // Private and protected property names carry NUL bytes.
        $withPrivate = 'O:8:"WP_Thing":2:{s:12:"'."\0".'WP_Thing'."\0".'id";i:7;s:7:"'."\0".'*'."\0".'name";s:1:"x";}';
        $described = $formatter->describe($withPrivate);

        self::assertSame('serialized', $described['format']);
        self::assertTrue(str_contains((string) $described['pretty'], '"id": 7') && str_contains((string) $described['pretty'], '"name": "x"'));
    }

    public function testSerializedValuesAreReadWithoutUnserialize(): void
    {
        self::assertSame([false], Serialized::decode('b:0;'));
        self::assertSame([null], Serialized::decode('N;'));
        self::assertSame([['a', '(reference to value 2)']], Serialized::decode('a:2:{i:0;s:1:"a";i:1;R:2;}'));
        self::assertSame([['__class' => 'Legacy', '__data' => 'x:1']], Serialized::decode('C:6:"Legacy":3:{x:1}'));

        self::assertSame(null, Serialized::decode('s:5:"abc";'), 'A wrong length is not serialized data.');
        self::assertSame(null, Serialized::decode('a:1:{i:0;N;}trailing'));
        self::assertSame(null, Serialized::decode(str_repeat('a:1:{i:0;', 100).'N;'.str_repeat('}', 100)), 'Nesting is limited.');
    }

    public function testRedisCliLinesEscapeEveryByte(): void
    {
        self::assertSame('"SET" "a \\"b\\"" "x\\ny\\x00\\xff\\\\"', Transfer::line(['SET', 'a "b"', "x\ny\x00\xff\\"]));
    }
}
