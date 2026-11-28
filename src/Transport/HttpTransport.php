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
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;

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
 *
 * Only the HTTP client's own errors become a TransportException, never
 * chained (the previous exception carries the request, body included). Its
 * message names the client's exception class and, when there is one, the
 * libcurl error code with libcurl's own name for it ("cURL error 28
 * (Timeout was reached)"), and nothing else: a client's message may quote
 * the request, and no list of encodings to scrub could be complete. Anything else, such as a TypeError or
 * Http::preventStrayRequests() in a test, is a bug to see and is thrown as
 * it is.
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
            throw new TransportException(self::describe('Could not reach Vodafone SMS', $e));
        } catch (HttpClientException|GuzzleException $e) {
            throw new TransportException(self::describe('Vodafone SMS request failed', $e));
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

    /**
     * "<what> (<exception class>): cURL error N (<libcurl's name for N>)."
     * Only the number is read from the client's message; the words come from
     * curl_strerror(), so nothing of the request can reach them.
     */
    private static function describe(string $what, \Throwable $e): string
    {
        $message = $what.' ('.$e::class.')';

        if (! preg_match('/cURL error (\d{1,3}):/', $e->getMessage(), $match)) {
            return $message.'.';
        }

        $code = (int) $match[1];
        $name = function_exists('curl_strerror') ? curl_strerror($code) : null;

        return $message.': cURL error '.$code.($name === null || $name === '' ? '' : ' ('.$name.')').'.';
    }
}
