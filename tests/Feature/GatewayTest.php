<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Events\AccountSuspended;
use BiztechEG\VodafoneSms\Events\SmsRequestRejected;
use BiztechEG\VodafoneSms\Events\SmsSubmitted;
use BiztechEG\VodafoneSms\Exceptions\AuthenticationException;
use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;
use BiztechEG\VodafoneSms\Exceptions\RequestRejectedException;
use BiztechEG\VodafoneSms\Exceptions\SenderNotAllowedException;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Exceptions\UnknownOutcomeException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Http\SecureHash;
use BiztechEG\VodafoneSms\Http\XmlPayload;
use BiztechEG\VodafoneSms\Support\SafeLog;
use BiztechEG\VodafoneSms\Tests\TestCase;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;

final class GatewayTest extends TestCase
{
    public function test_a_notification_send_posts_the_signed_xml(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $result = VodafoneSms::send('010 1234 5678', 'Your code is 4821', 'msg-1');

        $this->assertTrue($result->successful());
        $this->assertSame(Endpoint::Notification, $result->endpoint);

        $http->assertSent(function (Request $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://e3len.vodafone.com.eg/web2sms/sms/submit/Notification', $request->url());
            $this->assertStringStartsWith('application/xml', $request->header('Content-Type')[0]);

            $xml = new \DOMDocument;
            $xml->loadXML($request->body());
            $value = fn (string $tag) => $xml->getElementsByTagName($tag)->item(0)?->textContent;

            $this->assertSame('1', $value('AccountId'));
            $this->assertSame('password', $value('Password'));
            $this->assertSame('TenderEG', $value('SenderName'), 'the default sender alias resolves to its name');
            $this->assertSame('201012345678', $value('ReceiverMSISDN'));
            $this->assertSame('Your code is 4821', $value('SMSText'));
            $this->assertSame('msg-1', $value('ExternalTrxId'));

            $expected = SecureHash::compute(
                'AccountId=1&Password=password&SenderName=TenderEG&ReceiverMSISDN=201012345678&SMSText=Your code is 4821&ExternalTrxId=msg-1',
                self::DOC_SECRET,
            );
            $this->assertSame($expected, $value('SecureHash'));

            return true;
        });
    }

    public function test_the_package_http_client_is_not_the_app_one(): void
    {
        Http::fake();
        $this->fakeVodafoneHttp(self::successXml());

        VodafoneSms::send('01012345678', 'hi');

        Http::assertNothingSent();
    }

    public function test_sender_alias_and_name_and_unknown_sender(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        VodafoneSms::sender('promo')->send('01012345678', 'a');
        VodafoneSms::sender('TenderOffers')->send('01012345678', 'b');

        $senders = array_map(
            fn (array $pair) => (new \SimpleXMLElement($pair[0]->body()))->SMSList->SenderName->__toString(),
            $http->recorded()->all(),
        );
        $this->assertSame(['TenderOffers', 'TenderOffers'], $senders);

        $this->assertRaises(fn () => VodafoneSms::sender('Hacker'), SenderNotAllowedException::class, 'TenderEG, TenderOffers');
        $http->assertSentCount(2);
    }

    public function test_messages_are_validated_before_anything_is_sent(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $this->assertRaises(fn () => VodafoneSms::send('01312345678', 'x'), InvalidMessageException::class, 'Invalid receiver');
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', '   '), InvalidMessageException::class, 'empty');
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', "a\x01b"), InvalidMessageException::class, 'control');
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', str_repeat('ب', 67 * 6 + 1)), InvalidMessageException::class, 'max_segments');
        $this->assertRaises(fn () => VodafoneSms::send('+971501234567', 'x'), InvalidMessageException::class);

        $http->assertNothingSent();
    }

    public function test_notification_refuses_bulk(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml(3));

        $result = VodafoneSms::send(['01012345678', '01112345678', '01212345678'], 'same text');
        $this->assertCount(3, $result->messages);

        $numbers = array_map(fn ($i) => '0101234'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), range(1, 11));
        $this->assertRaises(fn () => VodafoneSms::send($numbers, 'bulk'), InvalidMessageException::class, 'campaign()');

        $http->assertSentCount(1);
    }

    public function test_send_many_different_messages(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml(2));

        $result = VodafoneSms::sendMany([
            SmsMessage::make('01012345678', 'code 1111'),
            SmsMessage::make('01112345678', 'code 2222', 'promo'),
        ]);

        $this->assertTrue($result->successful());
        $this->assertSame('TenderOffers', $result->messages[1]->message->sender);
        $http->assertSentCount(1);
    }

    public function test_rejection_throws_and_fires_an_event(): void
    {
        Event::fake();
        $this->fakeVodafoneHttp(self::errorXml(9014));

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), AuthenticationException::class, '9014');

        $this->assertInstanceOf(RequestRejectedException::class, $e);
        $this->assertSame(ErrorCode::WrongPassword, $e->errorCode());
        Event::assertDispatched(SmsRequestRejected::class, fn ($event) => $event->result->rawCode === 9014);
        Event::assertNotDispatched(SmsSubmitted::class);
    }

    public function test_non_authentication_rejection_is_a_plain_rejection(): void
    {
        $this->fakeVodafoneHttp(self::errorXml(9034, 'INTERNAL_SERVER_ERROR'));

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), RequestRejectedException::class, 'Sender name is not defined');

        $this->assertNotInstanceOf(AuthenticationException::class, $e);
        $this->assertTrue($e->category()?->needsAttention());
    }

    public function test_message_statuses_and_suspension_event(): void
    {
        Event::fake();
        $this->fakeVodafoneHttp(self::successXml(1, 'SUSPENDED'));

        $result = VodafoneSms::send('01012345678', 'x');

        $this->assertTrue($result->accepted());
        $this->assertFalse($result->successful());
        $this->assertSame(SmsStatus::Suspended, $result->first()?->status);
        Event::assertDispatched(AccountSuspended::class);
        Event::assertDispatched(SmsSubmitted::class);
    }

    public function test_connection_failure_is_a_transport_exception_without_the_body(): void
    {
        $this->fakeVodafoneHttp(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'secret code 4821'), TransportException::class, 'cURL error 28');

        $this->assertNull($e->getPrevious());
        $this->assertStringNotContainsString('password', $e->getMessage());
    }

    public function test_http_error_without_xml(): void
    {
        $this->fakeVodafoneHttp(fn () => Http::response('<html>Bad gateway</html>', 502));

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), TransportException::class, 'HTTP 502');
        $this->assertSame(502, $e->httpStatus);
    }

    public function test_http_error_with_xml_is_still_read(): void
    {
        $this->fakeVodafoneHttp(fn () => Http::response(self::errorXml(9013), 403));

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), AuthenticationException::class, 'whitelisted');
        $this->assertSame(ErrorCode::IpNotTrusted, $e->errorCode());
    }

    public function test_missing_secret_fails_before_sending(): void
    {
        config()->set('vodafone-sms.accounts.main.secret', null);
        $this->app->forgetInstance(AccountRepository::class);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();
        $http = $this->fakeVodafoneHttp(self::successXml());

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), ConfigurationException::class, 'secret is not set');
        $http->assertNothingSent();
    }

    public function test_auto_reference(): void
    {
        config()->set('vodafone-sms.auto_reference', true);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();
        $this->fakeVodafoneHttp(self::successXml());

        $result = VodafoneSms::send('01012345678', 'x');

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $result->submission->reference);
    }

    public function test_submit_to_a_chosen_endpoint(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        VodafoneSms::submit(Endpoint::Campaign, [SmsMessage::make('01012345678', 'x')]);

        $http->assertSent(fn (Request $r) => $r->url() === 'https://e3len.vodafone.com.eg/web2sms/sms/submit/');
    }

    public function test_prepare_does_not_send(): void
    {
        $http = $this->fakeVodafoneHttp(self::successXml());

        $submission = VodafoneSms::prepare([SmsMessage::make('٠١٠١٢٣٤٥٦٧٨', 'x', 'promo')]);

        $this->assertInstanceOf(Submission::class, $submission);
        $this->assertSame('201012345678', $submission->messages[0]->to);
        $this->assertSame('TenderOffers', $submission->messages[0]->sender);
        $http->assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsendableTexts(): array
    {
        return [
            'U+FFFF' => ["a\u{FFFF}b"],
            'U+FFFE' => ["a\u{FFFE}b"],
            'C1 control' => ["a\u{0085}b"],
            'DEL' => ["a\x7Fb"],
            'NUL' => ["a\x00b"],
            'escape' => ["a\x1Bb"],
        ];
    }

    #[DataProvider('unsendableTexts')]
    public function test_texts_xml_cannot_carry_are_refused(string $text): void
    {
        $sms = VodafoneSms::fake();

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', $text), InvalidMessageException::class, 'control characters');
        $sms->assertNothingSent();
    }

    public function test_an_unsendable_text_is_dropped_from_a_campaign_not_the_whole_chunk(): void
    {
        $sms = VodafoneSms::fake();

        $result = VodafoneSms::campaign([
            SmsMessage::make('01012345678', "bad \u{FFFF}"),
            SmsMessage::make('01112345678', 'good'),
        ]);

        $this->assertCount(1, $result->invalid);
        $this->assertSame(1, $result->submittedCount());
        $sms->assertSentTo('01112345678');
    }

    public function test_every_accepted_text_makes_well_formed_xml(): void
    {
        $texts = ["tab\tnew\nline\r\n", 'كود التفعيل 4821', 'emoji 😀 & <tag> "q" \'a\'', "\u{FDD0} \u{FFFD} \u{1F600}", '{[~]}|^€\\'];

        foreach ($texts as $text) {
            $submission = VodafoneSms::prepare([SmsMessage::make('01012345678', $text)], "ref & <x> \u{00E9}");
            $xml = XmlPayload::build('1', 'p&w<d>', 'HASH', $submission);

            $document = new \DOMDocument;
            $this->assertTrue(@$document->loadXML($xml), 'Not well-formed for: '.$text);
            $this->assertSame($text, $document->getElementsByTagName('SMSText')->item(0)?->textContent);
        }
    }

    public function test_a_reference_xml_cannot_carry_is_refused(): void
    {
        VodafoneSms::fake();

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x', "ref\u{FFFF}"), InvalidMessageException::class, 'reference');
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x', "ref\xC3"), InvalidMessageException::class, 'reference');
    }

    public function test_a_throwing_listener_does_not_fail_a_delivered_send(): void
    {
        config()->set('vodafone-sms.log_channel', 'stack');
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        Event::listen(SmsSubmitted::class, fn () => throw new \RuntimeException('listener boom'));
        $sms = VodafoneSms::fake();

        $result = VodafoneSms::send('01012345678', 'x');

        $this->assertTrue($result->successful());
        $sms->assertSentCount(1);
        $this->assertNotEmpty(array_filter($logged, fn ($line) => str_contains($line, 'vodafone-sms.listener-failed') && str_contains($line, 'RuntimeException')));
    }

    public function test_a_throwing_listener_does_not_lose_a_campaign(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 2);
        $calls = 0;
        Event::listen(SmsSubmitted::class, function () use (&$calls) {
            if (++$calls === 2) {
                throw new \RuntimeException('listener boom');
            }
        });
        $sms = VodafoneSms::fake();

        $result = VodafoneSms::campaign(['01000000001', '01000000002', '01000000003', '01000000004', '01000000005'], 'x');

        $this->assertSame(5, $result->submittedCount());
        $this->assertCount(3, $sms->submissions());
    }

    public function test_a_redirect_is_not_followed(): void
    {
        $http = $this->fakeVodafoneHttp(fn () => Http::response('', 307, ['Location' => 'http://elsewhere.example/steal']));

        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), TransportException::class, 'HTTP 307');
        $http->assertSentCount(1);
    }

    public function test_a_client_error_becomes_an_unchained_transport_exception_without_credentials(): void
    {
        config()->set('vodafone-sms.accounts.main.password', 'p&ss<1>');

        $leaks = ['p&ss', 'p&amp;ss', 'p%26ss', base64_encode('p&ss<1>'), self::DOC_SECRET, 'OTP_MARKER', '201012345678'];
        $errors = [
            new TransferException('blew up: <Password>p&amp;ss&lt;1&gt;</Password>, p&ss<1>, p%26ss%3C1%3E, '.base64_encode('p&ss<1>')),
            new TransferException('server echoed SMSText=OTP_MARKER ReceiverMSISDN=201012345678'),
            new ConnectionException('cURL error 28 posting p&ss<1> signed with '.self::DOC_SECRET),
            new ConnectionException('cURL error 56: Recv failure '.self::DOC_SECRET.' OTP_MARKER (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://e3len.vodafone.com.eg/'),
        ];

        foreach ($errors as $error) {
            $this->app->forgetInstance('vodafone-sms.http'); // fake() adds stubs; the first would answer every time
            $this->fakeVodafoneHttp(fn () => throw $error);

            $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'OTP_MARKER'), TransportException::class);

            $this->assertNull($e->getPrevious());
            $this->assertStringContainsString($error::class, $e->getMessage());

            foreach ($leaks as $leak) {
                $this->assertStringNotContainsString($leak, $e->getMessage(), $e->getMessage());
            }
        }

        $this->assertStringEndsWith('cURL error 56'.self::curlName(56).'.', $e->getMessage(), "libcurl's own words, none of the message's");
    }

    public function test_a_libcurl_error_keeps_its_code(): void
    {
        $this->fakeVodafoneHttp(fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://e3len.vodafone.com.eg/web2sms/sms/submit/Notification'
        ));

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), TransportException::class);

        $this->assertSame(
            'Could not reach Vodafone SMS ('.ConnectionException::class.'): cURL error 28'.self::curlName(28).'.',
            $e->getMessage(),
        );
    }

    public function test_a_campaign_json_carries_no_text_from_a_client_error(): void
    {
        $this->fakeVodafoneHttp(fn () => throw new TransferException('server echoed SMSText=OTP_MARKER ReceiverMSISDN=201012345678'));

        $json = (string) json_encode(VodafoneSms::campaign(['01012345678'], 'OTP_MARKER'));

        $this->assertSame(TransportException::class, json_decode($json, true)['chunks'][0]['error']['type']);
        $this->assertStringNotContainsString('OTP_MARKER', $json);
        $this->assertStringNotContainsString('201012345678', $json);
    }

    public function test_a_bug_is_not_hidden_as_a_transport_error(): void
    {
        $this->fakeVodafoneHttp(fn () => throw new \TypeError('a bug'));
        $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), \TypeError::class, 'a bug');
    }

    public function test_a_stray_request_is_not_hidden_as_a_transport_error(): void
    {
        /** @var Factory $http */
        $http = $this->app->make('vodafone-sms.http');
        $http->fake(['elsewhere.example/*' => $http->response('')]);
        $http->preventStrayRequests();

        try {
            VodafoneSms::campaign(['01012345678'], 'x');
            $this->fail('A stray request should have been thrown.');
        } catch (TransportException $e) {
            $this->fail('A stray request was hidden as a transport error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('without a matching fake', $e->getMessage());
        }
    }

    public function test_a_campaign_survives_a_throwing_listener_logger_and_exception_handler(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 1);
        config()->set('vodafone-sms.log_channel', 'stack');
        Log::listen(fn () => throw new \RuntimeException('logger boom'));
        Event::listen(SmsSubmitted::class, fn () => throw new \RuntimeException('listener boom'));
        $this->app->instance(ExceptionHandler::class, new class implements ExceptionHandler
        {
            public function report(\Throwable $e): void
            {
                throw new \RuntimeException('handler boom');
            }

            public function shouldReport(\Throwable $e): bool
            {
                return true;
            }

            public function render($request, \Throwable $e): never
            {
                throw $e;
            }

            public function renderForConsole($output, \Throwable $e): void {}
        });
        $sms = VodafoneSms::fake();

        $result = VodafoneSms::campaign(['01000000001', '01000000002', '01000000003'], 'x');

        $this->assertSame(3, $result->submittedCount());
        $this->assertCount(3, $sms->submissions());
        $this->assertTrue(VodafoneSms::send('01000000004', 'x')->successful());
    }

    public function test_an_unknown_status_with_nothing_else_may_have_been_sent(): void
    {
        $this->fakeVodafoneHttp('<SubmitSMSResponse><ResultStatus>PENDING</ResultStatus></SubmitSMSResponse>');
        Event::fake([SmsRequestRejected::class]);

        $e = $this->assertRaises(fn () => VodafoneSms::send('01012345678', 'x'), UnknownOutcomeException::class, 'may have been sent');

        $this->assertInstanceOf(TransportException::class, $e);
        $this->assertSame('PENDING', $e->result->rawStatus);
        Event::assertNotDispatched(SmsRequestRejected::class);
    }

    public function test_a_campaign_stops_on_an_unknown_outcome_and_does_not_offer_it_for_a_resend(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 1);
        $http = $this->fakeVodafoneHttp('<SubmitSMSResponse><ResultStatus>PENDING</ResultStatus></SubmitSMSResponse>');

        $result = VodafoneSms::campaign(['01000000001', '01000000002'], 'x');

        $http->assertSentCount(1);
        $this->assertInstanceOf(UnknownOutcomeException::class, $result->chunks[0]->error);
        $this->assertNull($result->chunks[0]->rejection());
        $this->assertTrue($result->chunks[1]->skipped);
        $this->assertSame(['201000000002'], array_map(fn (SmsMessage $m) => $m->to, $result->unsent()));
    }

    public function test_a_log_channel_that_cannot_be_built_does_not_lose_a_campaign(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 1);
        $this->app->bind(SafeLog::class, fn () => throw new \RuntimeException('channel construction failed'));
        $sms = VodafoneSms::fake();

        $result = VodafoneSms::campaign(['01000000001', '01000000002'], 'x');

        $this->assertSame(2, $result->submittedCount());
        $this->assertCount(2, $sms->submissions());
    }

    /**
     * ext-curl is not required: without curl_strerror() the message has the
     * code alone.
     */
    private static function curlName(int $code): string
    {
        return function_exists('curl_strerror') ? ' ('.curl_strerror($code).')' : '';
    }
}
