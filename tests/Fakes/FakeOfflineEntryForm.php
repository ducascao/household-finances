<?php

namespace Tests\Fakes;

use App\Contracts\OfflineEntryForm;
use App\Domain\OfflineEntries\OfflineEntryRow;
use App\Models\GoogleConnection;

/**
 * Formulário + planilha em memória. Linhas apagadas somem de $rows e os números das seguintes
 * não mudam (o teste usa os números como identidade da linha, como a planilha real antes de apagar).
 */
class FakeOfflineEntryForm implements OfflineEntryForm
{
    public bool $linked = true;

    /** @var list<OfflineEntryRow> */
    public array $rows = [];

    /** @var list<int> */
    public array $deleted = [];

    /** @var list<array{row: OfflineEntryRow, error: string}>|null */
    public ?array $errors = null;

    /** @var array{accounts: list<string>, categories: list<string>}|null */
    public ?array $options = null;

    public int $created = 0;

    public bool $failDelete = false;

    public function add(array $answers, string $email = 'eduardo@example.com', string $timestamp = '06/12/2026 14:30:00'): OfflineEntryRow
    {
        $row = new OfflineEntryRow(count($this->rows) + count($this->deleted) + 2, $timestamp, $email, $answers);
        $this->rows[] = $row;

        return $row;
    }

    public function create(GoogleConnection $connection, string $title, array $accounts, array $categories): array
    {
        $this->created++;
        $this->options = ['accounts' => $accounts, 'categories' => $categories];

        return [
            'form_id' => "form-{$this->created}",
            'spreadsheet_id' => "sheet-{$this->created}",
            'form_url' => "https://docs.google.com/forms/d/e/form-{$this->created}/viewform",
            'edit_url' => "https://docs.google.com/forms/d/form-{$this->created}/edit",
            'spreadsheet_url' => "https://docs.google.com/spreadsheets/d/sheet-{$this->created}",
        ];
    }

    public function updateOptions(GoogleConnection $connection, string $formId, array $accounts, array $categories): void
    {
        $this->options = ['accounts' => $accounts, 'categories' => $categories];
    }

    public function isLinkedTo(GoogleConnection $connection, string $formId, string $spreadsheetId): bool
    {
        return $this->linked;
    }

    public function rows(GoogleConnection $connection, string $spreadsheetId): array
    {
        return $this->rows;
    }

    public function deleteRows(GoogleConnection $connection, string $spreadsheetId, array $rowNumbers): void
    {
        if ($this->failDelete) {
            throw new \RuntimeException('Falha de rede ao apagar.');
        }

        $this->deleted = [...$this->deleted, ...$rowNumbers];
        $this->rows = array_values(array_filter($this->rows, fn (OfflineEntryRow $row): bool => ! in_array($row->rowNumber, $rowNumbers, true)));
    }

    public function writeErrors(GoogleConnection $connection, string $spreadsheetId, array $errors): void
    {
        $this->errors = $errors;
    }
}
