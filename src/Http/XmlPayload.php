<?php

namespace BiztechEG\VodafoneSms\Http;

use BiztechEG\VodafoneSms\Data\Submission;
use XMLWriter;

/**
 * Builds the SubmitSMSRequest body. XMLWriter escapes every value, so a text
 * containing & or < cannot break the document; the hash is computed over the
 * raw values, which is what the server sees once it parses the XML.
 *
 * @internal
 */
final class XmlPayload
{
    public const NAMESPACE = 'http://www.edafa.com/web2sms/sms/model/';

    public static function build(string $accountId, #[\SensitiveParameter] string $password, string $secureHash, Submission $submission): string
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('SubmitSMSRequest');
        $xml->writeAttribute('xmlns', self::NAMESPACE);
        $xml->writeElement('AccountId', $accountId);
        $xml->writeElement('Password', $password);
        $xml->writeElement('SecureHash', $secureHash);

        foreach ($submission->messages as $message) {
            $xml->startElement('SMSList');
            $xml->writeElement('SenderName', (string) $message->sender);
            $xml->writeElement('ReceiverMSISDN', $message->to);
            $xml->writeElement('SMSText', $message->text);
            $xml->endElement();
        }

        if ($submission->reference !== null) {
            $xml->writeElement('ExternalTrxId', $submission->reference);
        }

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }
}
