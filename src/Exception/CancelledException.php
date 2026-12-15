<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Exception;

/**
 * The operation was cancelled, typically because its timeout elapsed.
 */
class CancelledException extends MermanException
{
    /**
     * Cancellation reason reported by Merman, for example `deadline_exceeded`.
     */
    public function getReason(): ?string
    {
        $reason = $this->getDetails()['cancellation']['reason'] ?? null;

        return is_string($reason) ? $reason : null;
    }

    /**
     * Pipeline phase in which the operation stopped, for example `semantic` or `layout`.
     */
    public function getPhase(): ?string
    {
        $phase = $this->getDetails()['cancellation']['phase'] ?? null;

        return is_string($phase) ? $phase : null;
    }
}
