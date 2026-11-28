<?php

namespace BiztechEG\VodafoneSms\Exceptions;

use RuntimeException;

/**
 * Base class of every exception the package throws.
 *
 * Do not serialize one to queue or cache it: like any PHP exception, its
 * trace holds the arguments of every call on the stack, the SMS text and the
 * number included, unless zend.exception_ignore_args is On (the default in
 * php.ini-production, Off in php.ini-development). The package cannot clear
 * a trace. Queue what you need instead, such as $e->result (a SubmitResult
 * serializes without texts) or $e->getMessage() (which carries none).
 */
class VodafoneSmsException extends RuntimeException {}
