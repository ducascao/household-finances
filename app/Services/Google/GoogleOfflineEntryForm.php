<?php

namespace App\Services\Google;

use App\Contracts\OfflineEntryForm;
use App\Domain\OfflineEntries\OfflineEntryRow;
use App\Domain\OfflineEntries\OfflineFormOptions;
use App\Models\GoogleConnection;
use Google\Client;
use Google\Service\Forms;
use Google\Service\Sheets;
use RuntimeException;

/**
 * Google Forms + Google Sheets com a conta Google do lar (escopo drive.file: só arquivos criados pelo app).
 */
class GoogleOfflineEntryForm implements OfflineEntryForm
{
    public const ERRORS_SHEET = 'Erros';

    private const ERROR_HEADER = ['Carimbo de data/hora', 'E-mail', 'Descrição', 'Valor', 'Conta', 'Erro'];

    public function create(GoogleConnection $connection, string $title, array $accounts, array $categories): array
    {
        $client = $this->client($connection);
        $forms = new Forms($client);
        $sheets = new Sheets($client);

        $form = $forms->forms->create(new Forms\Form(['info' => ['title' => $title, 'documentTitle' => $title]]));
        $formId = (string) $form->getFormId();

        $forms->forms->batchUpdate($formId, new Forms\BatchUpdateFormRequest(['requests' => [
            ['updateFormInfo' => [
                'info' => ['description' => 'Lançamentos feitos fora de casa. O servidor importa as respostas e as apaga da planilha.'],
                'updateMask' => 'description',
            ]],
            // Exige login Google e registra o e-mail: o servidor só aceita membros do lar.
            ['updateSettings' => ['settings' => ['emailCollectionType' => 'VERIFIED'], 'updateMask' => 'emailCollectionType']],
            ...$this->questions($accounts, $categories),
        ]]));

        $forms->forms->setPublishSettings($formId, new Forms\SetPublishSettingsRequest([
            'publishSettings' => ['publishState' => ['isPublished' => true, 'isAcceptingResponses' => true]],
        ]));

        $spreadsheet = $sheets->spreadsheets->create(new Sheets\Spreadsheet([
            'properties' => ['title' => $title.' (respostas)', 'locale' => 'pt_BR', 'timeZone' => 'America/Sao_Paulo'],
            'sheets' => [['properties' => ['title' => self::ERRORS_SHEET]]],
        ]));
        $spreadsheetId = (string) $spreadsheet->getSpreadsheetId();
        $this->writeErrorSheet($sheets, $spreadsheetId, []);

        $form = $forms->forms->get($formId);

        return [
            'form_id' => $formId,
            'spreadsheet_id' => $spreadsheetId,
            'form_url' => (string) $form->getResponderUri(),
            'edit_url' => "https://docs.google.com/forms/d/{$formId}/edit",
            'spreadsheet_url' => (string) $spreadsheet->getSpreadsheetUrl(),
        ];
    }

    public function updateOptions(GoogleConnection $connection, string $formId, array $accounts, array $categories): void
    {
        $forms = new Forms($this->client($connection));
        $requests = [];

        foreach ($forms->forms->get($formId)->getItems() as $index => $item) {
            $options = match ($item->getTitle()) {
                OfflineFormOptions::ACCOUNT => $accounts,
                OfflineFormOptions::CATEGORY => $categories,
                default => null,
            };

            if ($options === null || $item->getQuestionItem() === null) {
                continue;
            }

            $requests[] = ['updateItem' => [
                'item' => [
                    'itemId' => $item->getItemId(),
                    'title' => $item->getTitle(),
                    'questionItem' => ['question' => [
                        'questionId' => $item->getQuestionItem()->getQuestion()->getQuestionId(),
                        'required' => true,
                        'choiceQuestion' => $this->dropdown($options),
                    ]],
                ],
                'location' => ['index' => $index],
                'updateMask' => 'questionItem.question.choiceQuestion.options',
            ]];
        }

        if ($requests !== []) {
            $forms->forms->batchUpdate($formId, new Forms\BatchUpdateFormRequest(['requests' => $requests]));
        }
    }

    public function isLinkedTo(GoogleConnection $connection, string $formId, string $spreadsheetId): bool
    {
        return (new Forms($this->client($connection)))->forms->get($formId)->getLinkedSheetId() === $spreadsheetId;
    }

    public function rows(GoogleConnection $connection, string $spreadsheetId): array
    {
        $sheets = new Sheets($this->client($connection));
        $title = $this->responsesSheet($sheets, $spreadsheetId)['title'];

        if ($title === null) {
            return [];
        }

        /** @var list<list<string>> $values */
        $values = $sheets->spreadsheets_values->get($spreadsheetId, "'{$title}'", ['valueRenderOption' => 'FORMATTED_VALUE'])->getValues() ?? [];
        $header = array_map(fn ($cell): string => trim((string) $cell), $values[0] ?? []);
        $emailColumn = $this->emailColumn($header);
        $rows = [];

        foreach (array_slice($values, 1) as $offset => $cells) {
            $cells = array_map(fn ($cell): string => (string) $cell, $cells);

            if (implode('', $cells) === '') {
                continue;
            }

            $answers = [];

            foreach ($header as $column => $question) {
                if ($column === 0 || $column === $emailColumn || $question === '') {
                    continue;
                }

                $answers[$question] = $cells[$column] ?? '';
            }

            $rows[] = new OfflineEntryRow(
                rowNumber: $offset + 2,
                timestamp: $cells[0] ?? '',
                email: $emailColumn !== null ? ($cells[$emailColumn] ?? '') : '',
                answers: $answers,
            );
        }

        return $rows;
    }

    public function deleteRows(GoogleConnection $connection, string $spreadsheetId, array $rowNumbers): void
    {
        $sheets = new Sheets($this->client($connection));
        $sheetId = $this->responsesSheet($sheets, $spreadsheetId)['id'];

        if ($sheetId === null || $rowNumbers === []) {
            return;
        }

        rsort($rowNumbers);

        // De baixo para cima, para os números das linhas restantes não mudarem.
        $requests = array_map(fn (int $row): array => ['deleteDimension' => ['range' => [
            'sheetId' => $sheetId, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row,
        ]]], array_values(array_unique($rowNumbers)));

        $sheets->spreadsheets->batchUpdate($spreadsheetId, new Sheets\BatchUpdateSpreadsheetRequest(['requests' => $requests]));
    }

    public function writeErrors(GoogleConnection $connection, string $spreadsheetId, array $errors): void
    {
        $this->writeErrorSheet(new Sheets($this->client($connection)), $spreadsheetId, $errors);
    }

    /**
     * @param  list<array{row: OfflineEntryRow, error: string}>  $errors
     */
    private function writeErrorSheet(Sheets $sheets, string $spreadsheetId, array $errors): void
    {
        $range = "'".self::ERRORS_SHEET."'";
        $sheets->spreadsheets_values->clear($spreadsheetId, $range, new Sheets\ClearValuesRequest);

        $values = [self::ERROR_HEADER];

        foreach ($errors as ['row' => $row, 'error' => $error]) {
            $values[] = [
                $row->timestamp, $row->email, $row->answer(OfflineFormOptions::DESCRIPTION),
                $row->answer(OfflineFormOptions::AMOUNT), $row->answer(OfflineFormOptions::ACCOUNT), $error,
            ];
        }

        $sheets->spreadsheets_values->update($spreadsheetId, $range.'!A1', new Sheets\ValueRange(['values' => $values]), ['valueInputOption' => 'RAW']);
    }

    /**
     * Aba onde o Forms grava as respostas: a que não é a de erros.
     *
     * @return array{id: int|null, title: string|null}
     */
    private function responsesSheet(Sheets $sheets, string $spreadsheetId): array
    {
        foreach ($sheets->spreadsheets->get($spreadsheetId)->getSheets() as $sheet) {
            $properties = $sheet->getProperties();

            if ($properties->getTitle() !== self::ERRORS_SHEET) {
                return ['id' => (int) $properties->getSheetId(), 'title' => (string) $properties->getTitle()];
            }
        }

        return ['id' => null, 'title' => null];
    }

    /**
     * @param  list<string>  $header
     */
    private function emailColumn(array $header): ?int
    {
        foreach ($header as $column => $title) {
            if ($column > 0 && preg_match('/e-?mail/i', $title) === 1) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $accounts
     * @param  list<string>  $categories
     * @return list<array<string, mixed>>
     */
    private function questions(array $accounts, array $categories): array
    {
        $items = [
            [OfflineFormOptions::DATE, 'Vazia = dia do envio.', false, ['dateQuestion' => ['includeYear' => true, 'includeTime' => false]]],
            [OfflineFormOptions::AMOUNT, 'Sem sinal, ex.: 45,90. Parcelado: o valor total.', true, ['textQuestion' => ['paragraph' => false]]],
            [OfflineFormOptions::DESCRIPTION, null, true, ['textQuestion' => ['paragraph' => false]]],
            [OfflineFormOptions::ACCOUNT, null, true, ['choiceQuestion' => $this->dropdown($accounts)]],
            [OfflineFormOptions::CATEGORY, 'Despesa ou receita vem da categoria.', true, ['choiceQuestion' => $this->dropdown($categories)]],
            [OfflineFormOptions::INSTALLMENTS, 'Só cartão: de 2 a 72. Vazio = à vista.', false, ['textQuestion' => ['paragraph' => false]]],
            [OfflineFormOptions::NOTES, null, false, ['textQuestion' => ['paragraph' => true]]],
        ];

        $requests = [];

        foreach ($items as $index => [$title, $help, $required, $question]) {
            $requests[] = ['createItem' => [
                'item' => array_filter([
                    'title' => $title,
                    'description' => $help,
                    'questionItem' => ['question' => ['required' => $required, ...$question]],
                ]),
                'location' => ['index' => $index],
            ]];
        }

        return $requests;
    }

    /**
     * @param  list<string>  $options
     * @return array<string, mixed>
     */
    private function dropdown(array $options): array
    {
        if ($options === []) {
            throw new RuntimeException('Não há opções para a lista do formulário.');
        }

        return ['type' => 'DROP_DOWN', 'options' => array_map(fn (string $value): array => ['value' => $value], $options)];
    }

    private function client(GoogleConnection $connection): Client
    {
        $client = GoogleClientOAuth::client();
        $token = $client->fetchAccessTokenWithRefreshToken($connection->refresh_token);

        if (($token['error'] ?? null) === 'invalid_grant') {
            throw new RuntimeException('A conexão com o Google expirou ou foi revogada: conecte de novo em Configurações → Google Drive (pelo localhost).');
        }

        if (isset($token['error'])) {
            throw new RuntimeException('O Google recusou o acesso: '.($token['error_description'] ?? $token['error']).'.');
        }

        return $client;
    }
}
