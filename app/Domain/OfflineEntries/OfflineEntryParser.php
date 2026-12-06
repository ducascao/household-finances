<?php

namespace App\Domain\OfflineEntries;

use App\Support\MoneyFormatter;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * Converte os textos da planilha: valor ("1.234,56", "1234,56", "1234.56", "R$ 12") e data ("dd/mm/aaaa" ou "aaaa-mm-dd").
 */
class OfflineEntryParser
{
    public static function amount(string $value): int
    {
        $clean = trim(str_replace(['R$', ' ', "\u{00A0}"], '', $value));

        if ($clean === '') {
            throw new InvalidArgumentException('Informe o valor.');
        }

        if (str_starts_with($clean, '-')) {
            throw new InvalidArgumentException('Informe o valor sem sinal: despesa ou receita vem da categoria.');
        }

        // Ponto como separador decimal ("1234.56"), comum no teclado do celular.
        if (preg_match('/^\d+\.\d{1,2}$/', $clean) === 1) {
            $clean = str_replace('.', ',', $clean);
        }

        try {
            $minor = MoneyFormatter::parseToMinor($clean);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException("Valor inválido: {$value}.");
        }

        if ($minor <= 0) {
            throw new InvalidArgumentException('O valor precisa ser maior que zero.');
        }

        return $minor;
    }

    /**
     * Data informada; vazia, vale o dia do envio (carimbo "dd/mm/aaaa hh:mm:ss").
     */
    public static function date(string $value, string $timestamp): Carbon
    {
        $value = trim($value);

        if ($value === '') {
            $value = trim(explode(' ', trim($timestamp))[0]);
        }

        foreach (['d/m/Y', 'j/n/Y', 'Y-m-d', 'd/m/y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value, 'America/Sao_Paulo');
            } catch (Throwable) {
                continue;
            }

            if ($date !== null && $date->format($format) === $value) {
                return $date;
            }
        }

        throw new InvalidArgumentException("Data inválida: {$value}.");
    }

    public static function installments(string $value): ?int
    {
        $value = trim($value);

        if ($value === '' || $value === '1') {
            return null;
        }

        if (preg_match('/^\d+$/', $value) !== 1 || (int) $value < 2 || (int) $value > 72) {
            throw new InvalidArgumentException('Parcelas: informe de 2 a 72 (ou deixe vazio).');
        }

        return (int) $value;
    }
}
