<?php

namespace App\Modules\Ses;

use RuntimeException;

/** Error al hablar con SES.Hospedajes. "permanent": reintentar no lo arregla. */
class SesException extends RuntimeException
{
    public function __construct(string $message, public bool $permanent = false)
    {
        parent::__construct($message);
    }
}
