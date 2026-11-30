<?php

namespace App\Support\SNSEC;

use RuntimeException;

class SnsecException extends RuntimeException
{
    public $reason;

    public function __construct(string $message, string $reason = 'snsec_error')
    {
        parent::__construct($message);
        $this->reason = $reason;
    }
}
