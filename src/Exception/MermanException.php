<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Exception;

use JsonException;
use Lukasss93\MermanPhp\Status;
use RuntimeException;
use Throwable;

/**
 * Base class of every error reported by Merman or by the native bridge.
 *
 * When the failure comes from the native library, {@see getPayload()} exposes the decoded
 * failure JSON (schema 1): `status`, `status_name`, `kind`, `message`, `capability_id` and an
 * optional `details` object.
 */
class MermanException extends RuntimeException
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        string $message,
        private readonly ?Status $status = null,
        private readonly array $payload = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status->value ?? 0, $previous);
    }

    /**
     * Builds the exception matching a native status code and its failure JSON.
     */
    public static function fromNative(int $code, string $payloadJson, string $context = ''): self
    {
        $status = Status::tryFrom($code);
        $payload = [];

        if ($payloadJson !== '') {
            try {
                $decoded = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
                $payload = is_array($decoded) ? $decoded : [];
            } catch (JsonException) {
                $payload = ['message' => $payloadJson];
            }
        }

        $message = is_string($payload['message'] ?? null) && $payload['message'] !== ''
            ? $payload['message']
            : sprintf('Merman returned status %d (%s)', $code, $status?->label() ?? 'unknown');

        if ($context !== '') {
            $message = $context . ': ' . $message;
        }

        return match ($status) {
            Status::InvalidArgument, Status::Utf8Error, Status::OptionsJsonError
                => new InvalidOptionsException($message, $status, $payload),
            Status::NoDiagram, Status::ParseError => new ParseException($message, $status, $payload),
            Status::RenderError, Status::CallbackError => new RenderException($message, $status, $payload),
            Status::UnsupportedOperation => new UnsupportedOperationException($message, $status, $payload),
            Status::ResourceLimitExceeded => new ResourceLimitException($message, $status, $payload),
            Status::Cancelled => new CancelledException($message, $status, $payload),
            Status::AbiMismatch, Status::AbiLayoutMismatch, Status::InvalidEngine
                => new LibraryException($message, $status, $payload),
            default => new self($message, $status, $payload),
        };
    }

    public function getStatus(): ?Status
    {
        return $this->status;
    }

    /**
     * Decoded native failure JSON, or an empty array for errors raised on the PHP side.
     *
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * Error kind: `generic`, `unknown-operation`, `missing-capability`, `reentrant-call` or `busy`.
     */
    public function getKind(): ?string
    {
        $kind = $this->payload['kind'] ?? null;

        return is_string($kind) ? $kind : null;
    }

    /**
     * Capability that is missing from the loaded artifact (only for `missing-capability` errors).
     */
    public function getCapabilityId(): ?string
    {
        $capability = $this->payload['capability_id'] ?? null;

        return is_string($capability) ? $capability : null;
    }

    /**
     * Additional structured details (diagnostics, resource limits, cancellation phase, ...).
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        $details = $this->payload['details'] ?? null;

        return is_array($details) ? $details : [];
    }

    /**
     * Parser/ASCII diagnostic (`code`, byte `span`, `field`, `diagram_type`) when available.
     *
     * @return array<string, mixed>|null
     */
    public function getDiagnostic(): ?array
    {
        $diagnostic = $this->getDetails()['diagnostic'] ?? null;

        return is_array($diagnostic) ? $diagnostic : null;
    }
}
