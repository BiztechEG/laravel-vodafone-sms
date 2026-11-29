<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Console\DoctorCommand;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Tests\Fixtures\LogChannelName;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\NullHandler;
use Monolog\Logger;

final class CommandsTest extends TestCase
{
    public function test_doctor_passes_a_good_config_without_printing_secrets(): void
    {
        $this->artisan('vodafone-sms:doctor')
            ->expectsOutputToContain('senders: otp => TenderEG, promo => TenderOffers')
            ->expectsOutputToContain('default sender: TenderEG')
            ->doesntExpectOutputToContain('password =')
            ->doesntExpectOutputToContain(self::DOC_SECRET)
            ->doesntExpectOutputToContain('second-password')
            ->assertSuccessful();
    }

    public function test_doctor_fails_missing_secrets_and_default_sender(): void
    {
        config()->set('vodafone-sms.accounts.broken', ['account_id' => '9', 'senders' => ['A', 'B']]);
        $this->app->forgetInstance(AccountRepository::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $this->artisan('vodafone-sms:doctor', ['--account' => ['broken']])
            ->expectsOutputToContain('password is not set')
            ->expectsOutputToContain('secret is not set')
            ->expectsOutputToContain('no default sender')
            ->assertFailed();
    }

    public function test_doctor_checks_the_log_channel(): void
    {
        config()->set('vodafone-sms.log_channel', 'stack');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: stack')->assertSuccessful();

        config()->set('vodafone-sms.log_channel', 'no-such-channel');
        $this->artisan('vodafone-sms:doctor')
            ->expectsOutputToContain('log_channel [no-such-channel]: [no-such-channel] is not in logging.channels')
            ->assertFailed();
    }

    public function test_doctor_fails_a_log_channel_laravel_would_replace_with_its_emergency_logger(): void
    {
        config()->set('logging.channels.broken', ['driver' => 'does-not-exist']);
        config()->set('logging.channels.mixed', ['driver' => 'stack', 'channels' => ['single', 'broken']]);
        config()->set('logging.channels.loop', ['driver' => 'stack', 'channels' => ['loop']]);

        config()->set('vodafone-sms.log_channel', 'broken');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log_channel [broken]: [broken] cannot be built')->assertFailed();

        config()->set('vodafone-sms.log_channel', 'mixed');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log_channel [mixed]: [broken] cannot be built')->assertFailed();

        config()->set('vodafone-sms.log_channel', 'loop');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('the stack [loop] contains itself')->assertFailed();
    }

    public function test_doctor_fails_a_log_channel_whose_tap_throws(): void
    {
        $this->app->bind('throwing-tap', fn () => new class
        {
            public function __invoke(mixed ...$arguments): void
            {
                throw new \RuntimeException('tap boom');
            }
        });
        config()->set('logging.channels.tapped', ['driver' => 'monolog', 'handler' => NullHandler::class, 'tap' => ['throwing-tap']]);
        config()->set('logging.channels.tapped-stack', ['driver' => 'stack', 'channels' => ['single', 'tapped']]);

        config()->set('vodafone-sms.log_channel', 'tapped');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log_channel [tapped]: [tapped] cannot be built: Laravel used its emergency logger')->assertFailed();

        config()->set('vodafone-sms.log_channel', 'tapped-stack');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log_channel [tapped-stack]: [tapped] cannot be built')->assertFailed();

        config()->set('logging.channels.tapped.tap', []);
        Log::forgetChannel('tapped-stack');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: tapped-stack')->assertSuccessful();
    }

    public function test_doctor_runs_each_tap_once_as_a_send_would(): void
    {
        $tap = new class
        {
            public int $runs = 0;

            public function __invoke(mixed ...$arguments): void
            {
                if (++$this->runs > 1) {
                    throw new \RuntimeException('this tap registers something once');
                }
            }
        };
        $this->app->instance('once-tap', $tap);
        config()->set('logging.channels.once', ['driver' => 'monolog', 'handler' => NullHandler::class, 'tap' => ['once-tap']]);
        config()->set('logging.channels.once-stack', ['driver' => 'stack', 'channels' => ['single', 'once']]);
        config()->set('vodafone-sms.log_channel', 'once-stack');

        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: once-stack')->assertSuccessful();

        $this->assertSame(1, $tap->runs);
        $this->assertArrayHasKey('once', Log::getChannels(), 'the member was built without the emergency fallback');
    }

    public function test_doctor_builds_again_a_stack_built_while_a_member_was_failing(): void
    {
        config()->set('logging.channels.child', ['driver' => 'does-not-exist']);
        config()->set('logging.channels.parent', ['driver' => 'stack', 'channels' => ['child']]);
        Log::channel('parent');
        config()->set('logging.channels.child', ['driver' => 'monolog', 'handler' => NullHandler::class]);
        Log::channel('child');
        config()->set('vodafone-sms.log_channel', 'parent');

        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: parent')->assertSuccessful();

        $handlers = Log::channel('parent')->getLogger()->getHandlers();
        $this->assertNotEmpty($handlers);
        $this->assertContainsOnlyInstancesOf(NullHandler::class, $handlers, 'the emergency logger is gone from the stack');
    }

    public function test_doctor_takes_stack_members_as_laravel_takes_them(): void
    {
        config()->set('logging.channels.objects', ['driver' => 'stack', 'channels' => [new Logger('memory', [new NullHandler])]]);
        config()->set('logging.channels.spaced', ['driver' => 'stack', 'channels' => 'single, single']);
        config()->set('logging.channels.listed', ['driver' => 'stack', 'channels' => 'single,single']);
        config()->set('logging.channels.odd', ['driver' => 'stack', 'channels' => [42]]);

        config()->set('vodafone-sms.log_channel', 'objects');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: objects')->assertSuccessful();

        config()->set('vodafone-sms.log_channel', 'listed');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: listed')->assertSuccessful();

        Log::forgetChannel('single');
        Log::channel(' single');
        $laravelTrims = array_key_exists('single', Log::getChannels());
        config()->set('logging.channels.padded', ['driver' => 'stack', 'channels' => [' single ']]);

        foreach (['spaced', 'padded'] as $stack) {
            config()->set('vodafone-sms.log_channel', $stack);
            $laravelTrims
                ? $this->artisan('vodafone-sms:doctor')->expectsOutputToContain("log channel: {$stack}")->assertSuccessful()
                : $this->artisan('vodafone-sms:doctor')
                    ->expectsOutputToContain('is not in logging.channels (this Laravel version does not trim')
                    ->assertFailed();
        }

        config()->set('vodafone-sms.log_channel', 'odd');
        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('neither a channel name nor a logger')->assertFailed();
    }

    public function test_doctor_takes_an_enum_stack_member_where_laravel_does(): void
    {
        config()->set('logging.channels.enums', ['driver' => 'stack', 'channels' => [LogChannelName::Single]]);
        config()->set('vodafone-sms.log_channel', 'enums');

        try {
            Log::forgetChannel('single');
            Log::driver(LogChannelName::Single);
            $laravelReadsEnums = array_key_exists('single', Log::getChannels());
        } catch (\Throwable) {
            $laravelReadsEnums = false;
        }

        $laravelReadsEnums
            ? $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: enums')->assertSuccessful()
            : $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('Laravel takes an enum as a channel name from 13.3 on')->assertFailed();
    }

    public function test_doctor_knows_which_laravel_versions_read_an_enum_channel_name(): void
    {
        $versions = [
            '13.39.0' => true, '13.3.0' => true, '13.x-dev' => true, '14.x-dev' => true, '14.0.0-beta1' => true,
            '13.2.0' => false, '13.0.0' => false, '13.0.0-beta1' => false, '12.40.0' => false, '10.48.0' => false,
            'dev-main' => false,
        ];

        foreach ($versions as $version => $reads) {
            $this->assertSame($reads, DoctorCommand::readsEnumChannelNames($version), $version);
        }
    }

    public function test_doctor_accepts_a_log_channel_built_at_runtime(): void
    {
        Log::build(['driver' => 'monolog', 'handler' => NullHandler::class]);
        config()->set('vodafone-sms.log_channel', 'ondemand');

        $this->artisan('vodafone-sms:doctor')->expectsOutputToContain('log channel: ondemand')->assertSuccessful();
    }

    public function test_doctor_fails_the_log_driver_in_production(): void
    {
        config()->set('vodafone-sms.driver', 'log');
        $this->app['env'] = 'production';

        $this->artisan('vodafone-sms:doctor')
            ->expectsOutputToContain('driver is "log" in production')
            ->assertFailed();
    }

    public function test_send_dry_run_shows_the_request_and_masks_the_password(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $this->artisan('vodafone-sms:send', ['to' => '01012345678', 'text' => 'كود 4821', '--sender' => 'promo', '--dry-run' => true])
            ->expectsOutputToContain('UTF-16 (Unicode)')
            ->expectsOutputToContain('Password=********&SenderName=TenderOffers&ReceiverMSISDN=201012345678')
            ->expectsOutputToContain('nothing was sent')
            ->assertSuccessful();

        $http->assertNothingSent();
    }

    public function test_send_for_real_reports_the_result(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $this->artisan('vodafone-sms:send', ['to' => '01012345678', 'text' => 'test', '--campaign' => true])
            ->expectsOutputToContain('SMSStatus: SUBMITTED')
            ->assertSuccessful();

        $http->assertSentCount(1);
    }

    public function test_send_reports_a_rejection_with_its_hint(): void
    {
        $this->fakeVodafoneHttp(self::errorXml(9021));

        $this->artisan('vodafone-sms:send', ['to' => '01012345678', 'text' => 'test'])
            ->expectsOutputToContain('key_mode')
            ->assertFailed();
    }

    public function test_send_refuses_an_invalid_number(): void
    {
        $this->artisan('vodafone-sms:send', ['to' => '123', 'text' => 'test'])
            ->expectsOutputToContain('Invalid receiver')
            ->assertFailed();
    }
}
