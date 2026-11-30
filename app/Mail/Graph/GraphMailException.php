<?php

namespace App\Mail\Graph;

use RuntimeException;

/**
 * Base of every failure of the Graph mail client. Messages are safe to store and
 * log: they never carry a token, a secret or a response body.
 */
abstract class GraphMailException extends RuntimeException {}
