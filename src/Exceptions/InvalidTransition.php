<?php

namespace WMS\Exceptions;

final class InvalidTransition extends WMSException
{
    public function __construct(string $number, string $status, string $action)
    {
        parent::__construct("{$number} is {$status}, it cannot be {$action}.");
    }
}
