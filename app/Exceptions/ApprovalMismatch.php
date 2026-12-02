<?php

namespace App\Exceptions;

use RuntimeException;

/** The human approved one thing, but the step now holds something different. */
class ApprovalMismatch extends RuntimeException {}