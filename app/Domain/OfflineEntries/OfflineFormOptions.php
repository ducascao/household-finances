<?php

namespace App\Domain\OfflineEntries;

use App\Enums\AccountVisibility;
use App\Models\Account;
use App\Models\Category;
use App\Models\GoogleConnection;
use Illuminate\Validation\ValidationException;

/**
 * Perguntas do formulário e as opções de "Conta" e "Categoria", com o caminho de volta (texto → id).
 * Contas: as ativas que quem conectou o Google vê (compartilhadas e as dele). Categorias: todas do lar.
 */
class OfflineFormOptions
{
    public const DATE = 'Data';

    public const AMOUNT = 'Valor';

    public const DESCRIPTION = 'Descrição';

    public const ACCOUNT = 'Conta';

    public const CATEGORY = 'Categoria';

    public const INSTALLMENTS = 'Parcelas';

    public const NOTES = 'Observações';

    /**
     * @return array<string, int> texto da opção => id da conta
     */
    public static function accounts(GoogleConnection $connection): array
    {
        if ($connection->connected_by === null) {
            throw ValidationException::withMessages(['connection' => 'A conexão com o Google não tem dono: conecte o Google de novo.']);
        }

        $accounts = Account::withoutGlobalScopes()
            ->where('household_id', $connection->household_id)
            ->whereNull('archived_at')
            ->where(fn ($query) => $query
                ->where('visibility', AccountVisibility::Shared->value)
                ->orWhere('owner_id', $connection->connected_by))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name']);

        return self::unique($accounts->map(fn (Account $account): array => [$account->name, $account->id])->all());
    }

    /**
     * @return array<string, int> texto da opção ("Pai › Filha") => id da categoria
     */
    public static function categories(GoogleConnection $connection): array
    {
        $categories = Category::withoutGlobalScopes()
            ->with(['parent' => fn ($query) => $query->withoutGlobalScopes()])
            ->where('household_id', $connection->household_id)
            ->get()
            ->sortBy(fn (Category $category): string => mb_strtolower($category->fullName()))
            ->values();

        return self::unique($categories->map(fn (Category $category): array => [$category->fullName(), $category->id])->all());
    }

    /**
     * Nomes repetidos ganham o id entre parênteses para a volta (texto → id) não ser ambígua.
     *
     * @param  list<array{string, int}>  $items
     * @return array<string, int>
     */
    private static function unique(array $items): array
    {
        $counts = array_count_values(array_map(fn (array $item): string => $item[0], $items));
        $options = [];

        foreach ($items as [$label, $id]) {
            $options[$counts[$label] > 1 ? "{$label} (#{$id})" : $label] = $id;
        }

        return $options;
    }
}
