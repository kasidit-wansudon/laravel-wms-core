<?php

namespace WMS\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The request was understood, but the warehouse is not in a state that allows it. */
abstract class WMSException extends RuntimeException
{
    /** @return array<string, mixed> */
    protected function details(): array
    {
        return [];
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage()] + $this->details(), 409);
    }

    public function report(): bool
    {
        return true; // part of daily work, not worth a log entry
    }
}
