<?php

namespace App\Services\Salla;

use RuntimeException;

/** رد من سلة لا يُكمَل معه الطلب. $state ما يفهمه المستدعي والواجهة. */
class SallaException extends RuntimeException
{
    public const RECONNECT = 'reconnect';
    public const DOWN = 'down';
    public const BUSY = 'busy';
    public const SCOPE = 'missing_scope';
    public const NOT_FOUND = 'not_found';
    public const REFUSED = 'refused';

    public function __construct(public readonly string $state, public readonly int $status = 0)
    {
        parent::__construct("Salla: {$state}" . ($status ? " ({$status})" : ''));
    }

    /** يزول وحده: تُعاد المحاولة. */
    public function temporary(): bool
    {
        return in_array($this->state, [self::DOWN, self::BUSY], true);
    }
}
