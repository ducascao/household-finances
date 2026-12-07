<?php

namespace App\Domain\CreditCard;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\CreditCard;
use App\Models\Invoice;
use Brick\Money\Money;

/**
 * Fatura atual (a mais antiga ainda não paga, inclusive vencida, como no Painel) e as futuras com valor
 * de cada cartão ativo e visível. Valores positivos = a pagar.
 */
class UpcomingInvoices
{
    /**
     * @param  list<int>|null  $accountIds  só esses cartões (null = todos)
     * @return list<array{account: Account, invoices: list<array{invoice: Invoice, due: Money, current: bool}>, total: Money}>
     */
    public function forCards(?array $accountIds = null): array
    {
        $accounts = Account::query()->active()
            ->where('type', AccountType::CreditCard->value)
            ->when($accountIds !== null, fn ($query) => $query->whereKey($accountIds))
            ->orderBy('name')
            ->get();

        $cards = [];

        foreach ($accounts as $account) {
            $card = CreditCard::query()->where('account_id', $account->id)->first();

            if ($card === null) {
                continue;
            }

            $unpaid = InvoiceTotals::addToQuery(Invoice::query())
                ->where('credit_card_id', $card->id)
                ->whereNull('paid_at')
                ->orderBy('reference_month')
                ->get();

            $invoices = [];
            $total = Money::zero($card->currency);

            foreach ($unpaid->values() as $index => $invoice) {
                $due = InvoiceTotals::amountDue($invoice);

                // A atual aparece mesmo zerada; as futuras, só com valor.
                if ($index > 0 && $due->isZero()) {
                    continue;
                }

                $invoices[] = ['invoice' => $invoice, 'due' => $due, 'current' => $index === 0];
                $total = $total->plus($due);
            }

            if ($invoices !== []) {
                $cards[] = ['account' => $account, 'invoices' => $invoices, 'total' => $total];
            }
        }

        return $cards;
    }
}
