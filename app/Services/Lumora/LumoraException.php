<?php

namespace App\Services\Lumora;

use RuntimeException;

/**
 * ردّ من لامورا لا يُكمَل معه الطلب.
 *
 * $state ما تفهمه الواجهة، و$apiCode كود لامورا نفسه، و$sent هل خرج الطلب.
 */
class LumoraException extends RuntimeException
{
    public const RECONNECT = 'reconnect';
    public const PLAN = 'lumora_plan';
    public const DOWN = 'down';
    public const BUSY = 'busy';
    public const BRANCH = 'branch_unavailable';
    public const SCOPE = 'missing_scope';
    public const REFUSED = 'refused';

    public function __construct(
        public readonly string $state,
        public readonly ?string $apiCode = null,
        public readonly int $status = 0,
        public readonly array $details = [],
    ) {
        parent::__construct("Lumora: {$state}" . ($apiCode ? " ({$apiCode})" : ''));
    }
}
