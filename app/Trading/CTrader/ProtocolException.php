<?php

namespace App\Trading\CTrader;

use RuntimeException;

class ProtocolException extends RuntimeException
{
    public readonly string $errorCode;

    public function __construct(string $errorCode = 'BROKER_ERROR')
    {
        $this->errorCode = preg_match('/\A[A-Z][A-Z0-9_]{0,63}\z/', $errorCode) === 1 ? $errorCode : 'BROKER_ERROR';

        parent::__construct('cTrader: '.$this->errorCode.'.');
    }
}
