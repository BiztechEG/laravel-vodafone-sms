<?php

namespace BiztechEG\VodafoneSms\Tests\Feature;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Events\AccountSuspended;
use BiztechEG\VodafoneSms\Exceptions\AuthenticationException;
use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;
use BiztechEG\VodafoneSms\Exceptions\SenderNotAllowedException;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Facades\VodafoneSms;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class CampaignTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function numbers(int $count): array
    {
        return array_map(fn (int $i) => '010'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), range(1, $count));
    }

    public function test_campaign_uses_the_campaign_url_and_chunks_at_1000(): void
    {
        $http = $this->fakeVodafoneHttp(function (Request $request) {
            $count = substr_count($request->body(), '<SMSList>');

            return Http::response(self::successXml($count));
        });

        $result = VodafoneSms::campaign(self::numbers(2500), 'Sale ends tonight', 'camp-9');

        $this->assertTrue($result->successful());
        $this->assertSame(2500, $result->total());
        $this->assertSame(2500, $result->submittedCount());
        $this->assertCount(3, $result->chunks);
        $this->assertSame([1000, 1000, 500], array_map(fn ($c) => $c->submission->count(), $result->chunks));
        $this->assertSame(['camp-9-1', 'camp-9-2', 'camp-9-3'], array_map(fn ($c) => $c->submission->reference, $result->chunks));

        $http->assertSentCount(3);
        $http->assertSent(fn (Request $r) => $r->url() === 'https://e3len.vodafone.com.eg/web2sms/sms/submit/');
    }

    public function test_invalid_numbers_and_repeats_are_dropped_and_reported(): void
    {
        $this->fakeVodafoneHttp(self::successXml(2));

        $result = VodafoneSms::campaign(['01012345678', '010 1234 5678', '+201012345678', '01312345678', '01112345678'], 'hello');

        $this->assertSame(2, $result->total());
        $this->assertSame(2, $result->duplicates);
        $this->assertCount(1, $result->invalid);
        $this->assertSame('01312345678', $result->invalid[0]['message']->to);
        $this->assertStringContainsString('Invalid receiver', $result->invalid[0]['reason']);
    }

    public function test_personalised_messages_with_the_same_number_are_kept(): void
    {
        $this->fakeVodafoneHttp(self::successXml(2));

        $result = VodafoneSms::campaign([
            SmsMessage::make('01012345678', 'first'),
            SmsMessage::make('01012345678', 'second'),
        ]);

        $this->assertSame(2, $result->total());
        $this->assertSame(0, $result->duplicates);
    }

    public function test_an_authentication_error_stops_the_remaining_chunks(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 2);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $calls = 0;
        $http = $this->fakeVodafoneHttp(function () use (&$calls) {
            $calls++;

            return Http::response($calls === 1 ? self::successXml(2) : self::errorXml(9013));
        });

        $result = VodafoneSms::campaign(self::numbers(6), 'x');

        $this->assertFalse($result->successful());
        $this->assertSame(2, $result->submittedCount());
        $this->assertSame(4, $result->notSubmittedCount());
        $this->assertNull($result->chunks[0]->error);
        $this->assertInstanceOf(AuthenticationException::class, $result->chunks[1]->error);
        $this->assertSame(ErrorCode::IpNotTrusted, $result->chunks[1]->rejection()?->errorCode());
        $this->assertTrue($result->chunks[2]->skipped);
        $this->assertCount(2, $result->failedChunks());
        $http->assertSentCount(2);

        $this->assertRaises(fn () => $result->throw(), AuthenticationException::class);
    }

    public function test_a_request_level_error_in_one_chunk_does_not_stop_the_others(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 2);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $calls = 0;
        $http = $this->fakeVodafoneHttp(function () use (&$calls) {
            $calls++;

            return Http::response($calls === 1 ? self::errorXml(9023) : self::successXml(2));
        });

        $result = VodafoneSms::campaign(self::numbers(4), 'x');

        $this->assertSame(2, $result->submittedCount());
        $this->assertNotNull($result->chunks[0]->error);
        $this->assertNull($result->chunks[1]->error);
        $http->assertSentCount(2);
    }

    public function test_a_transport_error_stops_the_campaign(): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', 1);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();

        $this->fakeVodafoneHttp(fn () => throw new ConnectionException('timeout'));

        $result = VodafoneSms::campaign(self::numbers(3), 'x');

        $this->assertInstanceOf(TransportException::class, $result->chunks[0]->error);
        $this->assertTrue($result->chunks[1]->skipped);
        $this->assertTrue($result->chunks[2]->skipped);
    }

    public function test_plain_numbers_need_a_text_and_bad_sender_throws(): void
    {
        $this->fakeVodafoneHttp(self::successXml());

        $this->assertRaises(fn () => VodafoneSms::campaign(['01012345678']), InvalidMessageException::class, 'needs a text');
        $this->assertRaises(
            fn () => VodafoneSms::campaign([SmsMessage::make('01012345678', 'x', 'Nope')]),
            SenderNotAllowedException::class,
        );
    }

    public function test_a_suspension_stops_the_remaining_chunks(): void
    {
        $this->useChunkSize(2);
        Event::fake([AccountSuspended::class]);
        $sms = VodafoneSms::fake();
        $sms->nextStatuses(SmsStatus::Suspended);

        $result = VodafoneSms::campaign(self::numbers(6), 'promo');

        $this->assertSame([false, true, true], array_map(fn ($c) => $c->skipped, $result->chunks));
        $this->assertCount(1, $sms->submissions());
        $this->assertCount(2, $sms->submissions()[0]->messages);
        $this->assertCount(4, $result->unsent());
        Event::assertDispatchedTimes(AccountSuspended::class, 1);
    }

    public function test_a_chunk_refused_by_the_rate_limit_stops_the_rest(): void
    {
        $this->useChunkSize(2);
        $sms = VodafoneSms::fake();
        $sms->nextStatuses(SmsStatus::Submitted)->nextStatuses(SmsStatus::FailedToSubmit);

        $result = VodafoneSms::campaign(self::numbers(6), 'promo');

        $this->assertSame([false, false, true], array_map(fn ($c) => $c->skipped, $result->chunks));
        $this->assertSame(2, $result->submittedCount());
        $this->assertSame(['201000000003', '201000000004', '201000000005', '201000000006'], array_map(fn ($m) => $m->to, $result->unsent()));
    }

    public function test_a_partly_rate_limited_chunk_does_not_stop_the_campaign(): void
    {
        $this->useChunkSize(2);
        $sms = VodafoneSms::fake();
        $sms->nextStatuses(SmsStatus::Submitted, SmsStatus::FailedToSubmit);

        $result = VodafoneSms::campaign(self::numbers(6), 'promo');

        $this->assertSame([false, false, false], array_map(fn ($c) => $c->skipped, $result->chunks));
        $this->assertSame(5, $result->submittedCount());
        $this->assertSame(['201000000002'], array_map(fn ($m) => $m->to, $result->unsent()));
    }

    public function test_unsent_leaves_out_chunks_with_an_unknown_outcome(): void
    {
        $this->useChunkSize(2);
        $sms = VodafoneSms::fake();
        $sms->nextStatuses(SmsStatus::Submitted)->throwNext(new TransportException('timeout'));

        $result = VodafoneSms::campaign(self::numbers(6), 'promo');

        // Chunk 2 may have gone out, so only the skipped chunk 3 is unsent.
        $this->assertSame(['201000000005', '201000000006'], array_map(fn ($m) => $m->to, $result->unsent()));
    }

    private function useChunkSize(int $size): void
    {
        config()->set('vodafone-sms.campaign.chunk_size', $size);
        $this->app->forgetInstance(\BiztechEG\VodafoneSms\VodafoneSms::class);
        VodafoneSms::clearResolvedInstances();
    }

    public function test_numbers_may_be_ints_or_stringables(): void
    {
        $sms = VodafoneSms::fake();
        $stringable = new class implements \Stringable
        {
            public function __toString(): string
            {
                return '01212345678';
            }
        };

        $result = VodafoneSms::campaign([1012345678, 201112345678, $stringable, 13], 'hi');

        $this->assertSame(3, $result->submittedCount());
        $this->assertCount(1, $result->invalid);
        $sms->assertSentTo('01012345678')->assertSentTo('01112345678')->assertSentTo('01212345678');
    }

    public function test_an_unsupported_recipient_type_is_a_clear_error(): void
    {
        VodafoneSms::fake();

        $this->assertRaises(fn () => VodafoneSms::campaign([['01012345678']], 'hi'), InvalidMessageException::class, 'array given');
    }

    /**
     * @return array<string, array{int|null, ResultStatus}>
     */
    public static function rejectionsEveryChunkWouldGet(): array
    {
        return [
            '9001 MaxSms' => [9001, ResultStatus::InvalidRequest],
            'no code' => [null, ResultStatus::GenericError],
            'unknown code' => [9999, ResultStatus::InvalidRequest],
            'inaccessible interface' => [null, ResultStatus::InaccessibleInterface],
        ];
    }

    #[DataProvider('rejectionsEveryChunkWouldGet')]
    public function test_a_rejection_every_chunk_would_get_stops_the_campaign(?int $code, ResultStatus $status): void
    {
        $this->useChunkSize(2);
        $fake = VodafoneSms::fake();
        $fake->respondUsing(fn ($account, $endpoint, $submission) => new SubmitResult(
            $account->name, $endpoint, $submission, $status, [], $code, $code === null ? null : ErrorCode::tryFrom($code),
        ));

        $result = VodafoneSms::campaign(self::numbers(6), 'promo');

        $this->assertSame([false, true, true], array_map(fn ($c) => $c->skipped, $result->chunks));
        $this->assertCount(6, $result->unsent());
    }

    public function test_a_rejection_about_one_chunk_lets_the_campaign_go_on(): void
    {
        $this->useChunkSize(2);
        VodafoneSms::fake()->rejectNext(ErrorCode::InvalidMsisdn);

        $result = VodafoneSms::campaign(self::numbers(6), 'promo');

        $this->assertSame([false, false, false], array_map(fn ($c) => $c->skipped, $result->chunks));
        $this->assertSame(4, $result->submittedCount());
    }
}
