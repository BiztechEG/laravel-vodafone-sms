<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use BiztechEG\VodafoneSms\Exceptions\SenderNotAllowedException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

final class AccountsTest extends TestCase
{
    public function test_each_account_signs_with_its_own_credentials_and_senders(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        VodafoneSms::send('01012345678', 'one');
        VodafoneSms::account('second')->send('01012345678', 'two');

        $bodies = array_map(fn (array $pair) => new \SimpleXMLElement($pair[0]->body()), $http->recorded()->all());

        $this->assertSame('1', (string) $bodies[0]->AccountId);
        $this->assertSame('TenderEG', (string) $bodies[0]->SMSList->SenderName);
        $this->assertSame('2', (string) $bodies[1]->AccountId);
        $this->assertSame('second-password', (string) $bodies[1]->Password);
        $this->assertSame('OtherBrand', (string) $bodies[1]->SMSList->SenderName, 'a single sender is the default');
        $this->assertNotSame((string) $bodies[0]->SecureHash, (string) $bodies[1]->SecureHash);
    }

    public function test_an_account_cannot_use_another_accounts_sender(): void
    {
        $this->fakeVodafoneHttp(self::successXml());

        $this->assertRaises(fn () => VodafoneSms::account('second')->sender('TenderEG'), SenderNotAllowedException::class);
    }

    public function test_unknown_account(): void
    {
        $this->assertRaises(fn () => VodafoneSms::account('nope'), ConfigurationException::class, '[nope] is not configured');
    }

    public function test_runtime_resolver_for_accounts_outside_config(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        VodafoneSms::resolveAccountsUsing(fn (string $name) => $name === 'tenant-7' ? [
            'account_id' => '777',
            'password' => 'p7',
            'secret' => 'S7',
            'senders' => ['Tenant7'],
        ] : null);

        $result = VodafoneSms::account('tenant-7')->send('01012345678', 'hi');

        $this->assertSame('tenant-7', $result->account);
        $http->assertSent(fn (Request $r) => str_contains($r->body(), '<AccountId>777</AccountId>'));
        $this->assertRaises(fn () => VodafoneSms::account('tenant-8'), ConfigurationException::class);
    }

    public function test_using_an_inline_account(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        VodafoneSms::using(['account_id' => '55', 'password' => 'x', 'secret' => 'y', 'senders' => ['Inline']], 'inline')
            ->send('01012345678', 'hi');

        $http->assertSent(fn (Request $r) => str_contains($r->body(), '<SenderName>Inline</SenderName>'));
    }

    public function test_shared_defaults_and_per_account_overrides(): void
    {
        config()->set('vodafone-sms.defaults.allow_international', true);
        config()->set('vodafone-sms.accounts.second.base_url', 'https://other.example.com/web2sms/sms/submit');
        $this->app->forgetInstance(AccountRepository::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $this->assertTrue(VodafoneSms::account()->account()->allowInternational);
        $this->assertSame('https://other.example.com/web2sms/sms/submit', VodafoneSms::account('second')->account()->baseUrl);
        $this->assertSame('https://e3len.vodafone.com.eg/web2sms/sms/submit', VodafoneSms::account()->account()->baseUrl);
    }

    public function test_senders_from_a_comma_string_and_no_default(): void
    {
        $account = Account::fromArray('x', ['senders' => 'A, B ,', 'account_id' => '1']);

        $this->assertSame(['A' => 'A', 'B' => 'B'], $account->senders);
        $this->assertRaises(fn () => $account->defaultSenderName(), ConfigurationException::class, 'no default sender');
    }

    public function test_plain_http_and_bad_key_mode_are_refused(): void
    {
        $this->assertRaises(fn () => Account::fromArray('x', ['base_url' => 'http://e3len.vodafone.com.eg']), ConfigurationException::class, 'https');
        $this->assertRaises(fn () => Account::fromArray('x', ['key_mode' => 'base64']), ConfigurationException::class, 'raw or hex');
    }

    public function test_max_segments_null_means_no_limit(): void
    {
        $this->assertNull(Account::fromArray('x', ['max_segments' => null])->maxSegments);
        $this->assertSame(6, Account::fromArray('x', [])->maxSegments);
        $this->assertSame(1, Account::fromArray('x', ['max_segments' => 0])->maxSegments);
    }

    public function test_secrets_never_show_in_dumps(): void
    {
        $gateway = VodafoneSms::account('second');
        $account = $gateway->account();

        $cloner = new VarCloner;
        $dumper = new CliDumper;

        ob_start();
        var_dump($account);
        $varDump = (string) ob_get_clean();

        $dumps = [
            'dump()/dd()' => (string) $dumper->dump($cloner->cloneVar($gateway), true),
            'var_dump' => $varDump,
            'print_r' => print_r($account, true),
            'var_export' => var_export($account, true),
            'json_encode' => (string) json_encode($account),
            '(array)' => print_r((array) $account, true),
        ];

        foreach ($dumps as $how => $dump) {
            $this->assertStringNotContainsString('second-password', $dump, $how);
            $this->assertStringNotContainsString('ABCDEF0123456789', $dump, $how);
        }

        $this->assertStringContainsString('[redacted]', $dumps['print_r']);
        $this->assertSame('second-password', $account->password());
    }

    public function test_an_account_cannot_be_serialized(): void
    {
        $this->assertRaises(fn () => serialize(VodafoneSms::account('second')->account()), \LogicException::class, 'cannot be serialized');
    }

    public function test_an_alias_spelled_like_another_sender_name_is_refused(): void
    {
        $this->assertRaises(
            fn () => VodafoneSms::using(['senders' => ['a' => 'b', 'b' => 'c']]),
            ConfigurationException::class,
            'the alias [b] is also a sender name',
        );
    }

    public function test_an_alias_equal_to_its_own_name_is_fine(): void
    {
        $account = VodafoneSms::using(['senders' => ['Brand' => 'Brand', 'otp' => 'Brand']])->account();

        $this->assertSame('Brand', $account->resolveSender('Brand'));
        $this->assertSame('Brand', $account->resolveSender('otp'));
    }

    public function test_an_account_senders_list_replaces_the_shared_one(): void
    {
        config()->set('vodafone-sms.defaults.senders', ['D1', 'D2']);
        config()->set('vodafone-sms.defaults.default_sender', 'D1');

        $own = VodafoneSms::using(['senders' => ['Mine'], 'default_sender' => 'Mine'])->account();
        $this->assertSame(['Mine' => 'Mine'], $own->senders);
        $this->assertRaises(fn () => $own->resolveSender('D2'), SenderNotAllowedException::class);

        $shared = VodafoneSms::using([])->account();
        $this->assertSame(['D1' => 'D1', 'D2' => 'D2'], $shared->senders);
    }

    public function test_an_account_senders_map_replaces_the_shared_one(): void
    {
        config()->set('vodafone-sms.defaults.senders', ['otp' => 'Shared']);

        $account = VodafoneSms::using(['senders' => ['promo' => 'Mine'], 'default_sender' => 'promo'])->account();

        $this->assertSame(['promo' => 'Mine'], $account->senders);
    }

    public function test_allow_international_reads_strings_as_booleans(): void
    {
        foreach (['false' => false, '0' => false, '' => false, 'true' => true, '1' => true] as $value => $expected) {
            $account = VodafoneSms::using(['senders' => ['B'], 'allow_international' => (string) $value])->account();
            $this->assertSame($expected, $account->allowInternational, "allow_international [{$value}]");
        }
    }

    public function test_passwords_and_secrets_are_not_trimmed(): void
    {
        $account = VodafoneSms::using(['account_id' => ' 7 ', 'password' => ' pass ', 'secret' => "sec\t", 'senders' => ['B']])->account();

        $this->assertSame('7', $account->accountId());
        $this->assertSame(' pass ', $account->password());
        $this->assertSame("sec\t", $account->secret());
        $this->assertFalse(VodafoneSms::using(['password' => '   ', 'senders' => ['B']])->account()->hasCredentials());
    }

    public function test_a_numeric_alias_stays_an_alias(): void
    {
        $account = VodafoneSms::using(['senders' => ['2020' => 'Brand', 'otp' => 'Other'], 'default_sender' => '2020'])->account();

        $this->assertSame(['2020' => 'Brand', 'otp' => 'Other'], $account->senders);
        $this->assertSame('Brand', $account->resolveSender('2020'));
        $this->assertSame(['A' => 'A', 'B' => 'B'], VodafoneSms::using(['senders' => ['A', 'B']])->account()->senders);
    }

    public function test_an_account_built_directly_refuses_an_ambiguous_alias(): void
    {
        $this->assertRaises(
            fn () => new Account('main', 'id', 'pass', 'secret', ['a' => 'b', 'b' => 'c']),
            ConfigurationException::class,
            'the alias [b] is also a sender name',
        );

        $account = new Account('main', 'id', 'pass', 'secret', ['otp' => 'Brand', 'Brand' => 'Brand']);
        $this->assertSame('Brand', $account->resolveSender('otp'));
    }
}
