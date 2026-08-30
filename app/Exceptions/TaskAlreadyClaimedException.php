<?php

namespace App\Exceptions;

use Exception;

class TaskAlreadyClaimedException extends Exception
{
    public function __construct(string $message = 'This task has already been claimed by another user.')
    {
        parent::__construct($message);
    }
}
