<?php

namespace BiztechEG\VodafoneSms\Exceptions;

/**
 * The sender is not one of the account's configured senders. Nothing was sent.
 */
class SenderNotAllowedException extends InvalidMessageException {}
