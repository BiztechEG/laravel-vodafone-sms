<?php

namespace BiztechEG\VodafoneSms\Exceptions;

/**
 * A missing or invalid setting: unknown account, missing secret, no default
 * sender, a bad key_mode. Nothing was sent.
 */
class ConfigurationException extends VodafoneSmsException {}
