<?php

namespace App\Contracts;

use App\Domain\OfflineEntries\OfflineEntryRow;
use App\Models\GoogleConnection;

/**
 * Formulário do Google Forms para lançar fora de casa e a planilha onde caem as respostas.
 * Implementação real em App\Services\Google\GoogleOfflineEntryForm; nos testes, um fake.
 * Formulário e planilha são criados pelo app, para o escopo drive.file da conexão alcançá-los.
 */
interface OfflineEntryForm
{
    /**
     * Cria o formulário (publicado, exige login e coleta o e-mail) e a planilha que vai receber as respostas.
     *
     * @param  list<string>  $accounts  opções da pergunta "Conta"
     * @param  list<string>  $categories  opções da pergunta "Categoria"
     * @return array{form_id: string, spreadsheet_id: string, form_url: string, edit_url: string, spreadsheet_url: string}
     */
    public function create(GoogleConnection $connection, string $title, array $accounts, array $categories): array;

    /**
     * Troca as opções das perguntas "Conta" e "Categoria".
     *
     * @param  list<string>  $accounts
     * @param  list<string>  $categories
     */
    public function updateOptions(GoogleConnection $connection, string $formId, array $accounts, array $categories): void;

    /**
     * O formulário já grava as respostas nesta planilha? (o vínculo é feito pelo usuário no Forms)
     */
    public function isLinkedTo(GoogleConnection $connection, string $formId, string $spreadsheetId): bool;

    /**
     * Respostas na aba do formulário, na ordem da planilha.
     *
     * @return list<OfflineEntryRow>
     */
    public function rows(GoogleConnection $connection, string $spreadsheetId): array;

    /**
     * Apaga as linhas (números de linha da planilha, a partir de 2).
     *
     * @param  list<int>  $rowNumbers
     */
    public function deleteRows(GoogleConnection $connection, string $spreadsheetId, array $rowNumbers): void;

    /**
     * Reescreve a aba "Erros" com as respostas que não puderam ser importadas (lista vazia limpa a aba).
     *
     * @param  list<array{row: OfflineEntryRow, error: string}>  $errors
     */
    public function writeErrors(GoogleConnection $connection, string $spreadsheetId, array $errors): void;
}
