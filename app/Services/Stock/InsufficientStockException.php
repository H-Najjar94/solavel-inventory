<?php

namespace App\Services\Stock;

/** The warehouse cannot supply the requested quantity. The surrounding transaction rolls back, so nothing moved. */
final class InsufficientStockException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $itemId)
    {
        parent::__construct($message);
    }
}
