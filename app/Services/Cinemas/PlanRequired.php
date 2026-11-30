<?php

namespace App\Services\Cinemas;

use RuntimeException;

/** API Cinéma refused a parameter that the plan doesn't include (403 `plan_required`). */
class PlanRequired extends RuntimeException {}
