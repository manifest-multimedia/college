<?php

namespace App\Services\Email;

class MailcowException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $uncertain = false)
    {
        parent::__construct($message);
    }
}
