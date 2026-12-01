<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Worker failure that also reports where in the SoundOn form it stopped.
 */
final class WorkerStepFailure extends RuntimeException
{
    /** @param list<string> $recentSteps */
    public function __construct(
        string $message,
        int $code,
        public readonly ?string $step = null,
        public readonly array $recentSteps = [],
        public readonly ?string $screenshot = null,
    ) {
        parent::__construct($message, $code);
    }

    /** Human-readable location appended to the stored release error. */
    public function locationSummary(): ?string
    {
        if ($this->step === null || $this->step === '') {
            return null;
        }

        $parts = ['Langkah terakhir di SoundOn: '.$this->step.'.'];
        if ($this->screenshot !== null && $this->screenshot !== '') {
            $parts[] = 'Screenshot worker: '.basename($this->screenshot).'.';
        }

        return implode(' ', $parts);
    }
}
