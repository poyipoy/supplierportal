<?php

namespace App\Exceptions;

use RuntimeException;

class MenuAccessException extends RuntimeException implements BusinessRuleViolation {}
