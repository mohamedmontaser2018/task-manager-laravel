<?php

namespace App\Exceptions;

use Exception;

class TaskDependencyNotDoneException extends Exception
{
    public function __construct(string $message = 'This task depends on another task that is not yet done.')
    {
        parent::__construct($message);
    }
}
