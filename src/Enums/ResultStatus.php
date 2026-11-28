<?php

namespace BiztechEG\VodafoneSms\Enums;

/**
 * The status of a whole request. SUCCESS means the messages were accepted;
 * every other known value means nothing in the request was sent. A value
 * this version does not know becomes Unknown; SubmitResult keeps the raw
 * text, and treats it as accepted when per-message statuses came with it.
 */
enum ResultStatus: string
{
    case Success = 'SUCCESS';
    case InvalidRequest = 'INVALID_REQUEST';
    case GenericError = 'GENERIC_ERROR';
    case InternalServerError = 'INTERNAL_SERVER_ERROR';
    case InaccessibleInterface = 'INACCESSIBLE_INTERFACE';
    case Fail = 'FAIL';
    case NoDataFound = 'NO_DATA_FOUND';
    /** A value this version of the package does not know. */
    case Unknown = 'UNKNOWN';

    public static function parse(?string $value): self
    {
        return self::tryFrom(strtoupper(trim((string) $value))) ?? self::Unknown;
    }
}
