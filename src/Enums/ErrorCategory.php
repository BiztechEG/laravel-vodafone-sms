<?php

namespace BiztechEG\VodafoneSms\Enums;

enum ErrorCategory: string
{
    /** Wrong account, password, Secure Hash or source IP. Fix the configuration; retrying cannot help. */
    case Authentication = 'authentication';
    /** The account is not set up for this (sender, interface, eligibility, quota). Ask Vodafone. */
    case Account = 'account';
    /** Something in the request itself. Fix the message; retrying the same request fails again. */
    case InvalidRequest = 'invalid_request';
    /** A failure on Vodafone's side. May work if retried later. */
    case Server = 'server';

    public function needsAttention(): bool
    {
        return $this === self::Authentication || $this === self::Account;
    }
}
