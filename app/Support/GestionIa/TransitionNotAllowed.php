<?php

namespace App\Support\GestionIa;

use RuntimeException;

/** A request move that the transition table (or its high-risk guard) refuses. The API answers 409 `transition_not_allowed`. */
final class TransitionNotAllowed extends RuntimeException {}
