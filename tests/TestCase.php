<?php

namespace BiztechEG\VodafoneSms\Tests;

use BiztechEG\VodafoneSms\VodafoneSmsServiceProvider;
use Closure;
use Illuminate\Http\Client\Factory;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** The secret from Vodafone's interface document examples. */
    public const DOC_SECRET = '0BAF4EACBFB84A1A87574DFEFC41525F';

    protected function getPackageProviders($app)
    {
        return [VodafoneSmsServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('vodafone-sms.accounts', [
            'main' => [
                'account_id' => '1',
                'password' => 'password',
                'secret' => self::DOC_SECRET,
                'senders' => ['otp' => 'TenderEG', 'promo' => 'TenderOffers'],
                'default_sender' => 'otp',
            ],
            'second' => [
                'account_id' => '2',
                'password' => 'second-password',
                'secret' => 'ABCDEF0123456789',
                'senders' => ['OtherBrand'],
            ],
        ]);
    }

    /**
     * Fake the package's own HTTP factory, so a test also proves which
     * factory the package uses. Unanswered requests fail the test.
     */
    protected function fakeVodafoneHttp(Closure|string $handler): Factory
    {
        /** @var Factory $factory */
        $factory = $this->app->make('vodafone-sms.http');
        $factory->fake(is_string($handler) ? fn () => $factory->response($handler, 200, ['Content-Type' => 'application/xml']) : $handler);
        $factory->preventStrayRequests();

        return $factory;
    }

    protected static function successXml(int $messages = 1, string $status = 'SUBMITTED'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<SubmitSMSResponse xmlns="http://www.edafa.com/web2sms/sms/model/">'
            .str_repeat("<SMSStatus>{$status}</SMSStatus>", $messages)
            .'<ResultStatus>SUCCESS</ResultStatus></SubmitSMSResponse>';
    }

    protected static function errorXml(int $code, string $status = 'INVALID_REQUEST'): string
    {
        // The namespace typo is copied from Vodafone's own samples on purpose.
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<SubmitSMSResponse xmls="http://ww.edafa.com/web2sms/sms/model/">'
            ."<ResultStatus>{$status}</ResultStatus><Description>{$code}</Description></SubmitSMSResponse>";
    }

    /**
     * @param  class-string<\Throwable>  $class
     */
    protected function assertRaises(Closure $callback, string $class, ?string $messageContains = null): \Throwable
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e, 'Got '.get_class($e).': '.$e->getMessage());

            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $e->getMessage());
            }

            return $e;
        }

        $this->fail("{$class} was not thrown.");
    }
}
