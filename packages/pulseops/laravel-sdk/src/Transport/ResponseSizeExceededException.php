<?php

namespace PulseOps\LaravelSdk\Transport;

use RuntimeException;

/**
 * Internal exception thrown when an HTTP response exceeds the bounded reception limit.
 */
final class ResponseSizeExceededException extends RuntimeException
{
}
