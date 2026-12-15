<?php declare(strict_types = 1);

namespace MailPoet\Mailer;

use MailPoet\RuntimeException;

/**
 * Thrown when sending is paused or waits for a retry after an error. The error itself
 * is logged where it happened; this only stops the current sending run.
 */
class SendingOnHoldException extends RuntimeException {
}
