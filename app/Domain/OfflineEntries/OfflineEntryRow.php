<?php

namespace App\Domain\OfflineEntries;

/**
 * Uma resposta do formulário como está na planilha: número da linha, carimbo de data/hora,
 * e-mail de quem respondeu e as respostas pelo título da pergunta (texto, como a planilha mostra).
 */
final readonly class OfflineEntryRow
{
    /**
     * @param  array<string, string>  $answers
     */
    public function __construct(
        public int $rowNumber,
        public string $timestamp,
        public string $email,
        public array $answers,
    ) {}

    public function answer(string $question): string
    {
        return trim($this->answers[$question] ?? '');
    }

    /**
     * Identidade da resposta, para não importar duas vezes se a linha não for apagada.
     */
    public function fingerprint(): string
    {
        $answers = $this->answers;
        ksort($answers);

        return hash('sha256', 'offline-form|'.$this->timestamp.'|'.mb_strtolower(trim($this->email)).'|'.json_encode($answers));
    }
}
