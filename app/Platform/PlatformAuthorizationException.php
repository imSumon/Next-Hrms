<?php

namespace App\Platform;

use RuntimeException;

/** M3-A: the actor lacks the platform permission an operation requires. Nothing was changed. */
final class PlatformAuthorizationException extends RuntimeException {}
