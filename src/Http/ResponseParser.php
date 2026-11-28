<?php

namespace BiztechEG\VodafoneSms\Http;

use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use DOMDocument;
use DOMElement;

/**
 * Reads a SubmitSMSResponse. Elements are matched by local name only:
 * Vodafone's own error samples misspell the namespace (xmls=, ww.), so
 * depending on it could reject real answers.
 *
 * @internal
 */
final class ResponseParser
{
    public static function parse(string $body, string $account, Endpoint $endpoint, Submission $submission, ?int $httpStatus = null): SubmitResult
    {
        $body = trim($body);

        if ($body === '' || ! str_contains($body, '<')) {
            throw new TransportException('Vodafone SMS returned an empty or non-XML response.', $httpStatus);
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            // LIBXML_NONET: never fetch anything the document points at.
            $loaded = $document->loadXML($body, LIBXML_NONET | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded || $document->documentElement === null) {
            throw new TransportException('Vodafone SMS returned a response that is not valid XML.', $httpStatus);
        }

        if ($document->doctype !== null) {
            throw new TransportException('Vodafone SMS returned XML with a DOCTYPE, which is refused.', $httpStatus);
        }

        $statuses = [];
        $resultStatus = null;
        $description = null;

        foreach ($document->documentElement->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            match (strtolower($node->localName ?? '')) {
                'smsstatus' => $statuses[] = SmsStatus::parse($node->textContent),
                'resultstatus' => $resultStatus = trim($node->textContent),
                'description' => $description = trim($node->textContent),
                default => null,
            };
        }

        if ($resultStatus === null) {
            throw new TransportException('Vodafone SMS returned XML without a ResultStatus.', $httpStatus);
        }

        $rawCode = $description !== null && ctype_digit($description) ? (int) $description : null;

        return new SubmitResult(
            account: $account,
            endpoint: $endpoint,
            submission: $submission,
            status: ResultStatus::parse($resultStatus),
            statuses: $statuses,
            rawCode: $rawCode,
            errorCode: $rawCode === null ? null : ErrorCode::tryFrom($rawCode),
            rawStatus: mb_substr($resultStatus, 0, 64),
        );
    }
}
