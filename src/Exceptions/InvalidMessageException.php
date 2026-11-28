<?php

namespace BiztechEG\VodafoneSms\Exceptions;

/**
 * A message was refused before it was sent: an invalid number, empty text,
 * too many segments, a sender the account does not have, or too many
 * messages for the notification interface. Nothing was sent.
 */
class InvalidMessageException extends VodafoneSmsException {}
