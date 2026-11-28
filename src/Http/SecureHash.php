<?php

namespace BiztechEG\VodafoneSms\Http;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Data\Submission;

/**
 * The SecureHash Vodafone checks on every request (interface document,
 * section 5): an upper-case hex HMAC-SHA256 of the request's fields joined as
 * name=value pairs with "&", in the order of the interface table. Values go
 * in raw (no URL encoding), as UTF-8. SMSList itself is not a pair; each of
 * its children is, message by message. ExternalTrxId is the last pair, and
 * only when it is sent.
 *
 * @internal
 */
final class SecureHash
{
    public static function stringToSign(string $accountId, #[\SensitiveParameter] string $password, Submission $submission): string
    {
        $pairs = ['AccountId='.$accountId, 'Password='.$password];

        foreach ($submission->messages as $message) {
            $pairs[] = 'SenderName='.$message->sender;
            $pairs[] = 'ReceiverMSISDN='.$message->to;
            $pairs[] = 'SMSText='.$message->text;
        }

        if ($submission->reference !== null) {
            $pairs[] = 'ExternalTrxId='.$submission->reference;
        }

        return implode('&', $pairs);
    }

    public static function compute(string $stringToSign, #[\SensitiveParameter] string $key): string
    {
        return strtoupper(hash_hmac('sha256', $stringToSign, $key));
    }

    public static function forAccount(Account $account, Submission $submission): string
    {
        return self::compute(
            self::stringToSign($account->accountId(), $account->password(), $submission),
            $account->hmacKey(),
        );
    }
}
