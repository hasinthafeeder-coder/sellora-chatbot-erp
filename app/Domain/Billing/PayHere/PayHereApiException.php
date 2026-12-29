<?php

namespace App\Domain\Billing\PayHere;

use RuntimeException;

/**
 * Transport / authentication failure talking to the PayHere Merchant API.
 * Messages never contain credentials or access tokens.
 */
class PayHereApiException extends RuntimeException {}
