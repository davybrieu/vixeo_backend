<?php

namespace App\Services\Assistants;

use RuntimeException;

/** A mistake of the assistant (wrong argument, unknown title…): told to it, so it can correct itself. */
class AssistantToolError extends RuntimeException {}
