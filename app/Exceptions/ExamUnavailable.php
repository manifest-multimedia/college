<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ExamUnavailable extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, 'Your examination is temporarily unavailable. Please notify your invigilator.');
    }
}
