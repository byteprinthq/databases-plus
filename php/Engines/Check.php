<?php

declare(strict_types=1);

namespace Databases\Engines;

use Closure;
use Databases\Rules;
use Databases\Trouble;
use Throwable;

/** The steps of a check: each only makes sense when the one before worked, so the first that fails is the answer. */
final class Check
{
    /** @var list<array{step: string, good: bool, why?: string, details?: string}> */
    private array $steps = [];

    /** @var list<string> */
    private array $notes = [];

    public ?string $version = null;

    public function step(string $name, Closure $work): bool
    {
        if (! $this->good()) {
            return false;
        }
        try {
            $work();
            $this->steps[] = ['step' => $name, 'good' => true];
        } catch (Throwable $error) {
            $trouble = Trouble::from($error);
            $this->steps[] = array_filter(['step' => $name, 'good' => false, 'why' => ($trouble->about['why'] ?? '') === 'host_signin' ? Rules::say('wire_signin') : $trouble->getMessage(), 'details' => $trouble->about['details'] ?? null], fn (mixed $one): bool => $one !== null);
        }

        return $this->good();
    }

    public function note(string $what): void
    {
        $this->notes[] = $what;
    }

    public function good(): bool
    {
        return array_all($this->steps, fn (array $step): bool => $step['good']);
    }

    /** @return array{good: bool, version: string|null, steps: list<array{step: string, good: bool, why?: string, details?: string}>, notes: list<string>} */
    public function answer(): array
    {
        return ['good' => $this->good(), 'version' => $this->version, 'steps' => $this->steps, 'notes' => $this->notes];
    }
}
