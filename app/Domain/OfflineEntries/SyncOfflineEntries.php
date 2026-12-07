<?php

namespace App\Domain\OfflineEntries;

use App\Contracts\OfflineEntryForm;
use App\Domain\CreditCard\CreateInstallmentPurchase;
use App\Domain\Transactions\CreateTransaction;
use App\Models\GoogleConnection;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Importa as respostas do formulário: cada linha vira um lançamento (ou compra parcelada) em nome de quem
 * respondeu, e as linhas importadas são apagadas da planilha. Linhas com problema ficam e o motivo vai para
 * a aba "Erros". Uma resposta já importada (mesma identidade) não é lançada de novo, só apagada.
 */
class SyncOfflineEntries
{
    public function __construct(
        private readonly OfflineEntryForm $form,
        private readonly CreateTransaction $createTransaction,
        private readonly CreateInstallmentPurchase $createInstallments,
    ) {}

    public function execute(GoogleConnection $connection): SyncResult
    {
        $formId = $connection->offline_form_id;
        $spreadsheetId = $connection->offline_spreadsheet_id;

        if ($formId === null || $spreadsheetId === null) {
            throw new RuntimeException('O formulário ainda não foi criado: rode app:offline-form:setup.');
        }

        if (! $this->form->isLinkedTo($connection, $formId, $spreadsheetId)) {
            throw new RuntimeException('O formulário ainda não grava na planilha do app: no Forms, Respostas → Vincular ao Planilhas → planilha existente.');
        }

        $accounts = OfflineFormOptions::accounts($connection);
        $categories = OfflineFormOptions::categories($connection);

        $done = [];
        $errors = [];
        $imported = 0;
        $duplicates = 0;

        foreach ($this->form->rows($connection, $spreadsheetId) as $row) {
            try {
                if ($this->import($connection, $row, $accounts, $categories)) {
                    $imported++;
                } else {
                    $duplicates++;
                }

                $done[] = $row->rowNumber;
            } catch (ValidationException $e) {
                $errors[] = ['row' => $row, 'error' => implode(' ', array_merge(...array_values($e->errors())))];
            } catch (InvalidArgumentException $e) {
                $errors[] = ['row' => $row, 'error' => $e->getMessage()];
            }
        }

        if ($done !== []) {
            $this->form->deleteRows($connection, $spreadsheetId, $done);
        }

        $this->form->writeErrors($connection, $spreadsheetId, $errors);
        $this->form->updateOptions($connection, $formId, array_keys($accounts), array_keys($categories));

        return new SyncResult($imported, $duplicates, $errors);
    }

    /**
     * @param  array<string, int>  $accounts
     * @param  array<string, int>  $categories
     * @return bool false quando a resposta já tinha sido importada
     */
    private function import(GoogleConnection $connection, OfflineEntryRow $row, array $accounts, array $categories): bool
    {
        $hash = $row->fingerprint();

        if (Transaction::withoutGlobalScopes()->where('household_id', $connection->household_id)->where('import_hash', $hash)->exists()) {
            return false;
        }

        $actor = $this->respondent($connection, $row);

        $account = $row->answer(OfflineFormOptions::ACCOUNT);
        $category = $row->answer(OfflineFormOptions::CATEGORY);

        if (! isset($accounts[$account])) {
            throw new InvalidArgumentException("Conta não encontrada: \"{$account}\".");
        }

        if (! isset($categories[$category])) {
            throw new InvalidArgumentException("Categoria não encontrada: \"{$category}\".");
        }

        $description = $row->answer(OfflineFormOptions::DESCRIPTION);

        if ($description === '') {
            throw new InvalidArgumentException('Informe a descrição.');
        }

        $data = [
            'account_id' => $accounts[$account],
            'category_id' => $categories[$category],
            'amount' => OfflineEntryParser::amount($row->answer(OfflineFormOptions::AMOUNT)),
            'date' => OfflineEntryParser::date($row->answer(OfflineFormOptions::DATE), $row->timestamp)->toDateString(),
            'description' => $description,
            'notes' => $row->answer(OfflineFormOptions::NOTES) ?: null,
            'paid_by' => $actor->id,
        ];
        $installments = OfflineEntryParser::installments($row->answer(OfflineFormOptions::INSTALLMENTS));

        DB::transaction(function () use ($actor, $data, $installments, $hash): void {
            $transaction = $installments === null
                ? $this->createTransaction->execute($actor, $data)
                : Transaction::withoutGlobalScopes()
                    ->where('installment_group_id', $this->createInstallments->execute($actor, [...$data, 'installments' => $installments])->id)
                    ->orderBy('installment_number')
                    ->firstOrFail();

            $transaction->forceFill(['import_hash' => $hash])->save();
        });

        return true;
    }

    private function respondent(GoogleConnection $connection, OfflineEntryRow $row): User
    {
        $email = mb_strtolower(trim($row->email));

        // A conta Google conectada ao lar vale por quem a conectou (o e-mail do Google pode ser outro).
        if ($email !== '' && $email === mb_strtolower(trim($connection->email)) && $connection->connected_by !== null) {
            $email = mb_strtolower((string) User::query()->whereKey($connection->connected_by)->value('email'));
        }

        $user = $email === '' ? null : User::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->whereHas('households', fn ($query) => $query->whereKey($connection->household_id))
            ->first();

        if ($user === null) {
            throw new InvalidArgumentException("E-mail de quem respondeu não é de um membro do lar: \"{$row->email}\".");
        }

        if ($user->current_household_id !== $connection->household_id) {
            throw new InvalidArgumentException('Quem respondeu está usando outro lar no sistema.');
        }

        return $user;
    }
}
