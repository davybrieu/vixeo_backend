<?php

namespace App\Services\Cinemas;

use RuntimeException;

/** API Cinéma refused the request itself (a cursor it no longer knows, a wrong parameter). */
class InvalidRequest extends RuntimeException {}
