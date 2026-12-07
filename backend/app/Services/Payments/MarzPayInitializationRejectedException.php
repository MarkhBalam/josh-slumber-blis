<?php

namespace App\Services\Payments;

use RuntimeException;

class MarzPayInitializationRejectedException extends RuntimeException
{
    public function __construct(
        public readonly string $rejectionCode
    ) {
        parent::__construct(
            'MarzPay collection initialization was rejected.'
        );
    }
}
