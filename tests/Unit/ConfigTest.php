<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\App\Config;
use App\App\ConfigException;
use App\Tests\Support\TempDir;
use App\Tests\Support\TestConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testValidConfigurationMergesDefaults(): void
    {
        $config = TestConfig::create();

        self::assertSame('Europe/Berlin', $config->string('app.timezone_display'));
        self::assertSame(20, $config->int('cron.time_budget_s'));
        self::assertSame(5, $config->int('net.pause_s.brouter'));
        self::assertSame(0.05, $config->float('compare.shift_max_delta_ratio'));
        self::assertTrue($config->bool('attribution.enabled'));
        self::assertSame('https://brouter.de/brouter/segments4', $config->nullableString('brouter.segments_url'));
        self::assertSame('https://orm.example.test', $config->string('app.base_url'));
    }

    public function testVersionComesFromVersionFile(): void
    {
        $expected = require dirname(__DIR__, 2) . '/src/version.php';

        self::assertSame($expected, TestConfig::create()->string('app.version'));
    }

    public function testOverridesWinAndNestedGroupsAreMergedKeyByKey(): void
    {
        $config = TestConfig::create(['net' => ['pause_s' => ['brouter' => 7]], 'cron' => ['time_budget_s' => 15]]);

        self::assertSame(7, $config->int('net.pause_s.brouter'));
        self::assertSame(10, $config->int('net.pause_s.overpass'), 'untouched sibling keeps its default');
        self::assertSame(15, $config->int('cron.time_budget_s'));
    }

    public function testListsAreReplacedNotMerged(): void
    {
        $config = Config::fromArray(array_replace_recursive(TestConfig::overrides(), ['schedule' => ['technical_retry_hours' => [12]]]));

        self::assertSame([12], $config->array('schedule.technical_retry_hours'));
    }

    public function testNullableUrlKeysMayBeDisabled(): void
    {
        $config = TestConfig::create(['brouter' => ['segments_url' => null, 'profiles_url' => null]]);

        self::assertNull($config->nullableString('brouter.segments_url'));
        self::assertNull($config->nullableString('brouter.profiles_url'));
    }

    public function testExampleConfigAloneIsRejectedWithAllRequiredKeys(): void
    {
        try {
            Config::fromArray([]);
            self::fail('Expected ConfigException');
        } catch (ConfigException $e) {
            foreach (['app.base_url', 'app.contact_url', 'auth.password_hash', 'auth.ip_hash_secret', 'cron.token', 'feed.token', 'mail.to', 'mail.from'] as $key) {
                self::assertStringContainsString("'{$key}'", $e->getMessage());
            }
        }
    }

    /**
     * T-CFG-01: missing required key / token too short / interval out of range, plus further invalid values.
     *
     * @return array<string,array{array<string,mixed>,string}>
     */
    public static function invalidConfigurations(): array
    {
        return [
            'required key missing' => [['app' => ['base_url' => '']], "'app.base_url'"],
            'required key missing (secret)' => [['auth' => ['ip_hash_secret' => '']], "'auth.ip_hash_secret'"],
            'cron token too short' => [['cron' => ['token' => 'abc123']], "'cron.token' muss aus mindestens 32 Hex-Zeichen"],
            'cron token not hex' => [['cron' => ['token' => str_repeat('z', 64)]], "'cron.token'"],
            'feed token too short' => [['feed' => ['token' => 'abc']], "'feed.token'"],
            'tokens identical' => [['feed' => ['token' => TestConfig::CRON_TOKEN]], 'müssen verschieden sein'],
            'interval below range' => [['schedule' => ['interval_days_default' => 1]], "'schedule.interval_days_default' muss zwischen 2 und 60"],
            'interval above range' => [['schedule' => ['interval_days_default' => 61]], "'schedule.interval_days_default'"],
            'password hash is plain text' => [['auth' => ['password_hash' => 'secret']], "'auth.password_hash'"],
            'base url over http in prod' => [['app' => ['base_url' => 'http://orm.example.test']], "'app.base_url' muss eine https-URL"],
            'invalid env' => [['app' => ['env' => 'staging']], "'app.env'"],
            'fake provider in prod' => [['routing' => ['provider' => 'fake']], "nur mit app.env = 'dev'"],
            'unknown provider' => [['routing' => ['provider' => 'osrm']], "'routing.provider'"],
            'unknown key (typo)' => [['cron' => ['tokn' => 'x']], "Unbekannter Konfigurationsschlüssel 'cron.tokn'"],
            'wrong type' => [['cron' => ['time_budget_s' => '20']], "'cron.time_budget_s' hat den falschen Typ"],
            'negative number' => [['limits' => ['overpass_per_day' => -1]], "'limits.overpass_per_day'"],
            'time budget out of range' => [['cron' => ['time_budget_s' => 120]], "'cron.time_budget_s'"],
            'lease not longer than budget' => [['cron' => ['lease_s' => 30, 'time_budget_s' => 30]], "'cron.lease_s' muss größer"],
            'ratio above 1' => [['findings' => ['change_delta_ratio' => 1.5]], "'findings.change_delta_ratio'"],
            'bad time zone' => [['app' => ['timezone_display' => 'Mars/Olympus']], "'app.timezone_display'"],
            'bad scheduled window' => [['cron' => ['scheduled_window' => '1-8']], "'cron.scheduled_window'"],
            'empty retry list' => [['schedule' => ['technical_retry_hours' => []]], "'schedule.technical_retry_hours'"],
            'mail recipient invalid' => [['mail' => ['to' => 'not-an-address']], "'mail.to'"],
            'brouter url not https' => [['brouter' => ['base_url' => 'ftp://brouter.de']], "'brouter.base_url'"],
            'group replaced by scalar' => [['net' => ['pause_s' => 5]], "'net.pause_s'"],
        ];
    }

    /**
     * @param array<string,mixed> $override
     */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationThrowsUnderstandableException(array $override, string $expectedFragment): void
    {
        try {
            TestConfig::create($override);
            self::fail('Expected ConfigException');
        } catch (ConfigException $e) {
            self::assertStringContainsString($expectedFragment, $e->getMessage());
        }
    }

    public function testDevEnvironmentAllowsHttpAndFakeProvider(): void
    {
        $config = TestConfig::create([
            'app' => ['env' => 'dev', 'base_url' => 'http://localhost:8080'],
            'routing' => ['provider' => 'fake'],
        ]);

        self::assertSame('fake', $config->string('routing.provider'));
    }

    public function testMailAddressesAreOnlyRequiredWhileMailIsEnabled(): void
    {
        $config = TestConfig::create(['mail' => ['enabled' => false, 'to' => '', 'from' => '']]);

        self::assertFalse($config->bool('mail.enabled'));
    }

    public function testAllProblemsAreReportedAtOnce(): void
    {
        try {
            TestConfig::create(['cron' => ['token' => 'short'], 'schedule' => ['interval_days_default' => 99]]);
            self::fail('Expected ConfigException');
        } catch (ConfigException $e) {
            self::assertStringContainsString("'cron.token'", $e->getMessage());
            self::assertStringContainsString("'schedule.interval_days_default'", $e->getMessage());
        }
    }

    public function testErrorMessageNeverContainsSecretValues(): void
    {
        try {
            TestConfig::create(['cron' => ['token' => 'super-secret-but-invalid']]);
            self::fail('Expected ConfigException');
        } catch (ConfigException $e) {
            self::assertStringNotContainsString('super-secret-but-invalid', $e->getMessage());
        }
    }

    public function testUnknownKeyLookupThrows(): void
    {
        $this->expectException(ConfigException::class);
        TestConfig::create()->get('does.not.exist');
    }

    public function testLoadFailsClearlyWhenConfigFileIsMissing(): void
    {
        $tmp = new TempDir();
        try {
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('config/config.php fehlt');
            Config::load($tmp->path . '/config.php');
        } finally {
            $tmp->remove();
        }
    }

    public function testLoadReadsFileAndRejectsNonArrayResult(): void
    {
        $tmp = new TempDir();
        try {
            file_put_contents($tmp->path . '/ok.php', '<?php return ' . var_export(TestConfig::overrides(), true) . ';');
            self::assertSame('https://orm.example.test', Config::load($tmp->path . '/ok.php')->string('app.base_url'));

            file_put_contents($tmp->path . '/bad.php', '<?php return "nope";');
            $this->expectException(ConfigException::class);
            Config::load($tmp->path . '/bad.php');
        } finally {
            $tmp->remove();
        }
    }
}
