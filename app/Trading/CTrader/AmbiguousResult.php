<?php

namespace App\Trading\CTrader;

class AmbiguousResult extends ProtocolException
{
    public function __construct(public readonly ?string $messageId = null)
    {
        parent::__construct('RESULT_UNKNOWN');
    }
}
