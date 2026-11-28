<?php

namespace BiztechEG\VodafoneSms\Enums;

/**
 * The error codes Vodafone returns in <Description> (interface document V5.0,
 * section 8). Codes about dates, reports and action logs belong to report
 * APIs and are listed so they are still named if they ever come back.
 */
enum ErrorCode: int
{
    case TooManyMessages = 9001;
    case MandatoryFieldEmpty = 9002;
    case InternationalNotAllowed = 9003;
    case InvalidDateValues = 9004;
    case NullOrEmptyFields = 9005;
    case MissingCredentials = 9006;
    case MissingStartDate = 9007;
    case MissingEndDate = 9008;
    case NoValidMessages = 9009;
    case ReportTooSoon = 9010;
    case AccountNotFound = 9011;
    case AccountNotRegistered = 9012;
    case IpNotTrusted = 9013;
    case WrongPassword = 9014;
    case InvalidRequest = 9015;
    case SmsIdEmpty = 9016;
    case EmptyRequiredFields = 9017;
    case DateRangeNotSupported = 9018;
    case DatesNotOrdered = 9019;
    case InvalidDateFormat = 9020;
    case WrongSecureHash = 9021;
    case EmptyReceiver = 9022;
    case InvalidMsisdn = 9023;
    case InquiryFailed = 9024;
    case ActionLogError = 9025;
    case LoggableActionsError = 9028;
    case AccountNotEligible = 9032;
    case InterfaceNotAccessible = 9033;
    case SenderNotDefined = 9034;
    case InvalidActionName = 9035;
    case NoActionLog = 9036;
    case StartIndexTooHigh = 9037;
    case QuotaNotFound = 9038;
    case ActionLogsUnavailable = 9039;

    public function description(): string
    {
        return match ($this) {
            self::TooManyMessages => 'SMS List exceeds the limit of MaxSms.',
            self::MandatoryFieldEmpty => 'One of the mandatory fields is empty.',
            self::InternationalNotAllowed => 'All given receivers have international MSISDN; local mode is enabled.',
            self::InvalidDateValues => 'Please ensure the values of the dates.',
            self::NullOrEmptyFields => 'Please ensure there are no null or empty fields.',
            self::MissingCredentials => 'Missing mandatory fields: accountId or password or secureHash.',
            self::MissingStartDate => 'Missing mandatory fields: startDate.',
            self::MissingEndDate => 'Missing mandatory fields: endDate.',
            self::NoValidMessages => 'There is no valid SMS Details.',
            self::ReportTooSoon => 'Cannot request more than one report within the allowed time interval.',
            self::AccountNotFound => 'Account not found.',
            self::AccountNotRegistered => 'Account is not registered on SMS-API.',
            self::IpNotTrusted => 'The given IP is not listed on the trusted IP list for the given account.',
            self::WrongPassword => 'Please enter the correct password.',
            self::InvalidRequest => 'This is not a valid request.',
            self::SmsIdEmpty => 'SMS ID is empty.',
            self::EmptyRequiredFields => 'Empty Required fields.',
            self::DateRangeNotSupported => 'Date ranges are not supported.',
            self::DatesNotOrdered => 'Dates are not ordered.',
            self::InvalidDateFormat => 'Dates are in invalid formats.',
            self::WrongSecureHash => 'Authorization failed, incorrect Secure Hash.',
            self::EmptyReceiver => 'Empty receiver MSISDN.',
            self::InvalidMsisdn => 'Invalid MSISDN.',
            self::InquiryFailed => 'Unable to inquire about the SMSs by SMS IDs.',
            self::ActionLogError => 'An error occurred while retrieving user action logs.',
            self::LoggableActionsError => 'Unable to fetch loggable actions.',
            self::AccountNotEligible => 'Account not eligible to send SMSAPI.',
            self::InterfaceNotAccessible => 'SMS-API Interface not accessible.',
            self::SenderNotDefined => 'Sender name is not defined for this account.',
            self::InvalidActionName => 'Invalid Action name format.',
            self::NoActionLog => 'No user action log found.',
            self::StartIndexTooHigh => 'Start index exceeds total results.',
            self::QuotaNotFound => 'Account Quota not found Exception.',
            self::ActionLogsUnavailable => 'Unable to fetch user action logs.',
        };
    }

    /**
     * What a developer should do about it, where the description alone does
     * not say.
     */
    public function hint(): ?string
    {
        return match ($this) {
            self::IpNotTrusted => 'Send from a whitelisted server, or ask Vodafone to add this server\'s outbound IP.',
            self::WrongSecureHash => 'Check the secret, then try the other key_mode (raw / hex).',
            self::WrongPassword, self::AccountNotFound => 'Check account_id and password for this account.',
            self::SenderNotDefined => 'Use a sender name Vodafone assigned to this account.',
            self::InterfaceNotAccessible => 'Ask Vodafone to enable this interface (notification or campaign) for the account.',
            self::InternationalNotAllowed => 'The account is local-only: send to Egyptian numbers.',
            self::TooManyMessages => 'The account MaxSms is below the size of this request: lower campaign.chunk_size (or notification.max_messages).',
            default => null,
        };
    }

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::MissingCredentials, self::AccountNotFound, self::AccountNotRegistered,
            self::IpNotTrusted, self::WrongPassword, self::WrongSecureHash => ErrorCategory::Authentication,

            self::InternationalNotAllowed, self::AccountNotEligible, self::InterfaceNotAccessible,
            self::SenderNotDefined, self::QuotaNotFound => ErrorCategory::Account,

            self::InquiryFailed, self::ActionLogError, self::LoggableActionsError,
            self::ActionLogsUnavailable => ErrorCategory::Server,

            default => ErrorCategory::InvalidRequest,
        };
    }
}
