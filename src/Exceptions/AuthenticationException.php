<?php

namespace BiztechEG\VodafoneSms\Exceptions;

/**
 * Vodafone refused the credentials, the Secure Hash or the source IP. Every
 * request from this account will fail the same way until the configuration
 * (or Vodafone's whitelist) is fixed.
 */
class AuthenticationException extends RequestRejectedException {}
