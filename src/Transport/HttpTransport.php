<?php

namespace BiztechEG\VodafoneSms\Transport;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Contracts\Transport;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Http\ResponseParser;
use BiztechEG\VodafoneSms\Http\SecureHash;
use BiztechEG\VodafoneSms\Http\XmlPayload;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

/**
 * Sends to Vodafone over HTTPS (TLS 1.2 or newer).
 *
 * It uses the package's own HTTP factory, which has no event dispatcher, so
 * tools that record outgoing requests (Telescope, Pulse, Debugbar) never see
 * the password in the body.
 *
 * A request is never retried here: a timeout does not tell whether Vodafone
 * accepted it, and a retry could send the SMS twice. Redirects are not
 * followed either: a 307 or 308 would post the body, password included, to
 * whatever address the answer names.
 */
final class HttpTransport implements Transport
{
    public function __construct(private readonly Factory $http) {}

    public function submit(Account $account, Endpoint $endpoint, Submission $submission): SubmitResult
    {
        $accountId = $account->accountId();
        $password = $account->password();
        $hash = SecureHash::compute(SecureHash::stringToSign($accountId, $password, $submission), $account->hmacKey());
        $body = XmlPayload::build($accountId, $password, $hash, $submission);

        try {
            $response = $this->http
                ->timeout($account->timeout)
                ->connectTimeout($account->connectTimeout)
                ->withOptions(['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT])
                ->withoutRedirecting()
                ->accept('application/xml')
                ->withBody($body, 'application/xml; charset=UTF-8')
                ->post($endpoint->url($account->baseUrl));
        } catch (ConnectionException $e) {
            // Not chained: the previous exception carries the request, body included.
            throw new TransportException('Could not reach Vodafone SMS: '.self::firstLine($e->getMessage()));
        } catch (\Throwable $e) {
            // Any other client error (Guzzle's, a middleware's): not chained either.
            throw new TransportException('Vodafone SMS request failed ('.$e::class.'): '.self::firstLine($e->getMessage()));
        }

        try {
            return ResponseParser::parse($response->body(), $account->name, $endpoint, $submission, $response->status());
        } catch (TransportException $e) {
            if (! $response->successful()) {
                throw new TransportException("Vodafone SMS answered HTTP {$response->status()}.", $response->status());
            }

            throw $e;
        }
    }

    private static function firstLine(string $message): string
    {
        return mb_substr(strtok($message, "\n") ?: $message, 0, 200);
    }
}
