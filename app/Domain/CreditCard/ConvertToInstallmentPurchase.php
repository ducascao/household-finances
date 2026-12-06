<?php

namespace App\Domain\CreditCard;

use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\CreditCard;
use App\Models\InstallmentGroup;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ConvertToInstallmentPurchase
{
    public function __construct(
        private readonly AssignTransactionToInvoice $assign,
    ) {}

    /**
     * Transforma um lançamento avulso de cartão na parcela k de uma compra em N parcelas.
     * O valor do lançamento é o de cada parcela; as parcelas k+1..N entram nas faturas seguintes,
     * uma por mês, e as anteriores (faturas antigas) não são criadas.
     * A data da compra é a data do lançamento menos (k−1) meses.
     *
     * @param  array<string, mixed>  $data  installments (N), current (k, padrão 1)
     */
    public function execute(User $actor, Transaction $transaction, array $data): InstallmentGroup
    {
        /** @var array{installments: int|string, current?: int|string|null} $validated */
        $validated = Validator::make($data, [
            'installments' => ['required', 'integer', 'between:2,72'],
            'current' => ['nullable', 'integer', 'min:1'],
        ], attributes: ['installments' => 'parcelas', 'current' => 'parcela atual'])->validate();

        $count = (int) $validated['installments'];
        $current = (int) ($validated['current'] ?? 1);

        if ($current > $count) {
            throw ValidationException::withMessages(['current' => 'A parcela atual não pode passar do número de parcelas.']);
        }

        $account = Account::withoutGlobalScopes()->find($transaction->account_id);

        if ($account === null || ! $account->isVisibleTo($actor)) {
            throw ValidationException::withMessages(['transaction' => 'Sem acesso à conta deste lançamento.']);
        }

        $card = CreditCard::withoutGlobalScopes()->where('account_id', $account->id)->first();

        if (! $account->isCreditCard() || $card === null) {
            throw ValidationException::withMessages(['transaction' => 'Só lançamentos de cartão de crédito viram compra parcelada.']);
        }

        if ($transaction->isTransfer() || $transaction->installment_group_id !== null || $transaction->isAssetTrade()
            || $transaction->debt_id !== null || $transaction->asset_income_id !== null) {
            throw ValidationException::withMessages(['transaction' => 'Este lançamento não pode virar compra parcelada.']);
        }

        if (! $transaction->amount->isNegative()) {
            throw ValidationException::withMessages(['transaction' => 'Só despesas viram compra parcelada (estorno e receita não).']);
        }

        $invoice = $transaction->invoice_id !== null
            ? Invoice::withoutGlobalScopes()->findOrFail($transaction->invoice_id)
            : $this->assign->invoiceForPurchase($card, $transaction->date);

        if ($invoice->isPaid()) {
            throw ValidationException::withMessages(['transaction' => 'O lançamento está numa fatura paga.']);
        }

        $installment = $transaction->amount->abs()->getMinorAmount()->toInt();
        $description = trim($transaction->description);

        return DB::transaction(function () use ($transaction, $card, $invoice, $count, $current, $installment, $description): InstallmentGroup {
            $group = new InstallmentGroup([
                'account_id' => $transaction->account_id,
                'category_id' => $transaction->category_id,
                'total_amount' => -$installment * $count,
                'currency' => $transaction->currency,
                'installments' => $count,
                'description' => $description,
                'purchase_date' => $transaction->date->copy()->subMonthsNoOverflow($current - 1),
            ]);
            $group->household_id = $transaction->household_id;
            $group->save();

            $transaction->fill([
                'invoice_id' => $invoice->id,
                'competence_date' => $invoice->reference_month->copy(),
                'description' => "{$description} ({$current}/{$count})",
                'installment_group_id' => $group->id,
                'installment_number' => $current,
            ])->save();

            for ($number = $current + 1; $number <= $count; $number++) {
                $ahead = $number - $current;
                $next = $this->assign->invoiceFor($card, $invoice->reference_month->copy()->addMonthsNoOverflow($ahead));

                if ($next->isPaid()) {
                    throw ValidationException::withMessages([
                        'installments' => 'A fatura de '.$next->reference_month->format('m/Y').' já está paga.',
                    ]);
                }

                $parcel = new Transaction;
                $parcel->household_id = $transaction->household_id;
                $parcel->fill([
                    'account_id' => $transaction->account_id,
                    'category_id' => $transaction->category_id,
                    'amount' => -$installment,
                    'currency' => $transaction->currency,
                    'status' => TransactionStatus::Paid,
                    'date' => $transaction->date->copy()->addMonthsNoOverflow($ahead),
                    'competence_date' => $next->reference_month->copy(),
                    'description' => "{$description} ({$number}/{$count})",
                    'paid_by' => $transaction->paid_by,
                    'notes' => $transaction->notes,
                    'tags' => $transaction->tags,
                    'invoice_id' => $next->id,
                    'installment_group_id' => $group->id,
                    'installment_number' => $number,
                ])->save();
            }

            return $group;
        });
    }
}
