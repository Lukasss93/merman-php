<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

/**
 * Status codes of the Merman native ABI 4 (`MERMAN_NATIVE_STATUS_*`).
 */
enum Status: int
{
    case Ok = 0;
    case InvalidArgument = 1;
    case Utf8Error = 2;
    case OptionsJsonError = 3;
    case NoDiagram = 4;
    case ParseError = 5;
    case RenderError = 6;
    case UnsupportedOperation = 7;
    case Panic = 8;
    case InternalError = 9;
    case ResourceLimitExceeded = 10;
    case AbiMismatch = 11;
    case AbiLayoutMismatch = 12;
    case CallbackError = 13;
    case ReentrantCall = 14;
    case InvalidEngine = 15;
    case Busy = 16;
    case Cancelled = 17;

    /**
     * Kebab-case name used by Merman in its error payloads (`status_name`).
     */
    public function label(): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $this->name));
    }
}
