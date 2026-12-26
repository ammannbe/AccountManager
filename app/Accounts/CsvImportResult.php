<?php

namespace App\Accounts;

/**
 * Outcome of PersonRegisterCsv::import(): counts and errors with line numbers (0 = the whole file).
 * With any error nothing was applied.
 */
class CsvImportResult
{
    /** New persons (that would be) created. */
    public int $created = 0;

    /** Lines (that would be) assigned to a person. */
    public int $assigned = 0;

    /** Lines without a change (empty person columns or already that person). */
    public int $unchanged = 0;

    /** @var list<array{line: int, message: string}> */
    public array $errors = [];

    /** @var list<string> hints that do not stop the import (e.g. a new person without username) */
    public array $notes = [];

    public function __construct(public readonly bool $dryRun) {}

    public function error(int $line, string $message): void
    {
        $this->errors[] = ['line' => $line, 'message' => $message];
    }

    public function note(int $line, string $message): void
    {
        $this->notes[] = (string) __('Line :line: :message', ['line' => $line, 'message' => $message]);
    }

    public function fail(int $line, string $message): self
    {
        $this->error($line, $message);

        return $this;
    }

    public function applied(): bool
    {
        return ! $this->dryRun && $this->errors === [];
    }

    /**
     * @return list<string>
     */
    public function errorLines(): array
    {
        return array_map(fn (array $error): string => $error['line'] > 0
            ? (string) __('Line :line: :message', $error)
            : $error['message'], $this->errors);
    }

    public function summary(): string
    {
        $counts = ['created' => $this->created, 'assigned' => $this->assigned, 'unchanged' => $this->unchanged];

        if ($this->errors !== []) {
            return (string) __(':count errors, nothing was changed.', ['count' => count($this->errors)]);
        }

        return (string) __($this->dryRun
            ? 'Check only: :created new persons, :assigned lines to assign, :unchanged unchanged.'
            : ':created persons created, :assigned lines assigned, :unchanged unchanged.', $counts);
    }
}
