<?php

namespace BiztechEG\VodafoneSms;

use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Console\DoctorCommand;
use BiztechEG\VodafoneSms\Console\SendCommand;
use BiztechEG\VodafoneSms\Contracts\Transport;
use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use BiztechEG\VodafoneSms\Notifications\VodafoneSmsChannel;
use BiztechEG\VodafoneSms\Support\SafeLog;
use BiztechEG\VodafoneSms\Transport\HttpTransport;
use BiztechEG\VodafoneSms\Transport\LogTransport;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class VodafoneSmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vodafone-sms.php', 'vodafone-sms');

        // Everything is resolved lazily: no secret is read and nothing is sent
        // until the app actually uses the package. Config, the event
        // dispatcher and the driver are read at use time, not captured when
        // the manager is first resolved.

        $this->app->singleton(AccountRepository::class, fn (Application $app) => new AccountRepository(
            fn (): array => (array) $app->make('config')->get('vodafone-sms', [])
        ));

        // A private HTTP factory with no event dispatcher, so HTTP-client
        // events (and the tools that record them) never see the password.
        $this->app->singleton('vodafone-sms.http', fn () => new Factory);

        $this->app->bind(SafeLog::class, function (Application $app) {
            $channel = $app->make('config')->get('vodafone-sms.log_channel');

            return new SafeLog(is_string($channel) && $channel !== '' ? $app->make('log')->channel($channel) : null);
        });

        $this->app->singleton(VodafoneSms::class, fn (Application $app) => new VodafoneSms(
            $app->make(AccountRepository::class),
            fn (): Transport => $this->transport($app),
            fn (): Dispatcher => $app->make('events'),
            fn (): SafeLog => $app->make(SafeLog::class),
            fn (): array => self::options($app),
        ));

        $this->app->bind(VodafoneSmsChannel::class, fn (Application $app) => new VodafoneSmsChannel(
            $app->make(VodafoneSms::class)
        ));
    }

    public function boot(): void
    {
        $this->callAfterResolving(ChannelManager::class, function (ChannelManager $channels) {
            $channels->extend(VodafoneSmsChannel::NAME, fn ($app) => $app->make(VodafoneSmsChannel::class));
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/vodafone-sms.php' => $this->app->configPath('vodafone-sms.php'),
            ], 'vodafone-sms-config');

            $this->commands([DoctorCommand::class, SendCommand::class]);
        }
    }

    /**
     * @return array{notification_max: int, chunk_size: int, dedupe: bool, auto_reference: bool}
     */
    private static function options(Application $app): array
    {
        $config = $app->make('config');

        return [
            'notification_max' => max(1, (int) $config->get('vodafone-sms.notification.max_messages', 10)),
            'chunk_size' => max(1, min(1000, (int) $config->get('vodafone-sms.campaign.chunk_size', 1000))),
            'dedupe' => (bool) $config->get('vodafone-sms.campaign.dedupe', true),
            'auto_reference' => (bool) $config->get('vodafone-sms.auto_reference', false),
        ];
    }

    private function transport(Application $app): Transport
    {
        $config = $app->make('config');
        $driver = (string) $config->get('vodafone-sms.driver', 'vodafone');

        return match ($driver) {
            'vodafone' => new HttpTransport($app->make('vodafone-sms.http')),
            'log' => new LogTransport($this->logChannel($app, $config->get('vodafone-sms.log_channel'))),
            default => throw new ConfigurationException("Vodafone SMS driver [{$driver}] is unknown: use vodafone or log."),
        };
    }

    private function logChannel(Application $app, mixed $channel): LoggerInterface
    {
        $log = $app->make('log');

        return is_string($channel) && $channel !== '' ? $log->channel($channel) : $log->channel();
    }
}
