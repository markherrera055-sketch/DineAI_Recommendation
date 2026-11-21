<?php

namespace App\Services\Recommendations\Evaluation;

use RuntimeException;

/**
 * The evaluation cannot run: an unreadable or tampered dataset, an evaluation model that
 * belongs to another dataset or split, or data this environment must not use.
 */
class EvaluationException extends RuntimeException {}
