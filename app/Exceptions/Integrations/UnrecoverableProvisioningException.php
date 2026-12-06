<?php

declare(strict_types=1);

namespace App\Exceptions\Integrations;

final class UnrecoverableProvisioningException extends ExternalProvisioningException
{
    private bool $unknownLearner = false;

    /** @param  array<string, mixed>  $metadata */
    public static function unknownLearner(string $message, int $code = 0, array $metadata = []): self
    {
        $exception                 = new self($message, $code, null, $metadata);
        $exception->unknownLearner = true;

        return $exception;
    }

    public function isUnknownLearner(): bool
    {
        return $this->unknownLearner;
    }

    public function getValidationErrors(): mixed
    {
        return data_get($this->metaData, 'validation_errors', []);
    }
}
