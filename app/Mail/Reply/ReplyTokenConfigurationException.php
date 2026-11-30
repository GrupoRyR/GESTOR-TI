<?php

namespace App\Mail\Reply;

use RuntimeException;

/**
 * The reply token cannot be computed because APP_KEY is not usable. Fail closed: no tag is made and
 * none is accepted. The message names the problem, never the key.
 */
final class ReplyTokenConfigurationException extends RuntimeException {}
