<?php

namespace App\Domain\OfflineEntries;

use App\Contracts\OfflineEntryForm;
use App\Models\GoogleConnection;
use Illuminate\Validation\ValidationException;

/**
 * Cria no Google do lar o formulário de lançamentos fora de casa e a planilha de respostas.
 */
class SetupOfflineForm
{
    public const TITLE = 'Finanças de Casa — lançamentos';

    public function __construct(
        private readonly OfflineEntryForm $form,
    ) {}

    /**
     * @return array{form_id: string, spreadsheet_id: string, form_url: string, edit_url: string, spreadsheet_url: string}
     */
    public function execute(GoogleConnection $connection, bool $replace = false): array
    {
        if ($connection->offline_form_id !== null && ! $replace) {
            throw ValidationException::withMessages([
                'connection' => 'O formulário já foi criado. Use --replace para criar outro (o anterior deixa de ser lido).',
            ]);
        }

        $created = $this->form->create(
            $connection,
            self::TITLE,
            array_keys(OfflineFormOptions::accounts($connection)),
            array_keys(OfflineFormOptions::categories($connection)),
        );

        $connection->forceFill([
            'offline_form_id' => $created['form_id'],
            'offline_spreadsheet_id' => $created['spreadsheet_id'],
        ])->save();

        return $created;
    }
}
