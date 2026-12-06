<?php

use App\Domain\Accounts\CreateAccount;
use App\Domain\CreditCard\AssignTransactionToInvoice;
use App\Domain\CreditCard\ConvertToInstallmentPurchase;
use App\Domain\CreditCard\CreateInstallmentPurchase;
use App\Domain\Transactions\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\Household;
use App\Models\InstallmentGroup;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-09-20 10:00:00');

    $this->household = Household::factory()->create();
    $this->user = User::factory()->withTwoFactor()->inHousehold($this->household)->create();
    $this->partner = User::factory()->withTwoFactor()->inHousehold($this->household)->create();
    $this->category = Category::factory()->expense()->create(['household_id' => $this->household->id, 'name' => 'Carro']);
    $this->income = Category::factory()->income()->create(['household_id' => $this->household->id]);

    // Fecha dia 3, vence dia 10: compra em 25/09 cai na fatura de outubro.
    $this->makeCard = fn (User $owner, string $visibility = 'private') => app(CreateAccount::class)->execute($owner, [
        'name' => 'Cartão '.$visibility, 'type' => 'credit_card', 'visibility' => $visibility, 'currency' => 'BRL',
        'card_closing_day' => 3, 'card_due_day' => 10, 'card_limit' => 500000,
    ]);
    $this->card = ($this->makeCard)($this->user);

    $this->spend = fn (array $overrides = []) => app(CreateTransaction::class)->execute($this->user, [
        'account_id' => $this->card->id, 'category_id' => $this->category->id, 'amount' => 31050,
        'date' => '2026-09-25', 'description' => 'Revisão', 'notes' => 'Troca de peças', 'tags' => ['carro'],
        ...$overrides,
    ]);

    $this->convert = fn (Transaction $transaction, int $count, ?int $current = null, ?User $actor = null) => app(ConvertToInstallmentPurchase::class)
        ->execute($actor ?? $this->user, $transaction, ['installments' => $count, 'current' => $current]);

    $this->rows = fn (InstallmentGroup $group) => Transaction::where('installment_group_id', $group->id)
        ->with('invoice')->orderBy('installment_number')->get()
        ->map(fn (Transaction $t) => [
            $t->description, $t->amount->getMinorAmount()->toInt(), $t->date->toDateString(), $t->invoice->reference_month->format('Y-m'),
        ])->all();
});

it('1ª de 3: o lançamento vira a parcela 1 e as outras entram nas faturas seguintes', function () {
    $transaction = ($this->spend)();

    $group = ($this->convert)($transaction, 3);

    expect(($this->rows)($group))->toBe([
        ['Revisão (1/3)', -31050, '2026-09-25', '2026-10'],
        ['Revisão (2/3)', -31050, '2026-10-25', '2026-11'],
        ['Revisão (3/3)', -31050, '2026-11-25', '2026-12'],
    ])
        ->and($group->total_amount->getMinorAmount()->toInt())->toBe(-93150)
        ->and($group->installments)->toBe(3)
        ->and($group->description)->toBe('Revisão')
        ->and($group->purchase_date->toDateString())->toBe('2026-09-25')
        ->and($transaction->fresh()->installment_number)->toBe(1);
});

it('7ª de 12: cria só as parcelas 8 a 12 e a compra fica 6 meses antes', function () {
    $transaction = ($this->spend)(['amount' => 3700, 'description' => 'Assinatura']);

    $group = ($this->convert)($transaction, 12, 7);
    $rows = ($this->rows)($group);

    expect($rows)->toHaveCount(6)
        ->and($rows[0])->toBe(['Assinatura (7/12)', -3700, '2026-09-25', '2026-10'])
        ->and($rows[5])->toBe(['Assinatura (12/12)', -3700, '2027-02-25', '2027-03'])
        ->and($group->purchase_date->toDateString())->toBe('2026-03-25')
        ->and($group->total_amount->getMinorAmount()->toInt())->toBe(-44400);
});

it('última parcela: só agrupa, sem criar lançamentos novos', function () {
    $transaction = ($this->spend)();

    $group = ($this->convert)($transaction, 4, 4);

    expect(($this->rows)($group))->toBe([['Revisão (4/4)', -31050, '2026-09-25', '2026-10']]);
});

it('mantém categoria, observações, tags e quem pagou em todas as parcelas', function () {
    $transaction = ($this->spend)(['paid_by' => $this->partner->id]);

    $group = ($this->convert)($transaction, 3);
    $parcels = Transaction::where('installment_group_id', $group->id)->get();

    expect($parcels->pluck('category_id')->unique()->all())->toBe([$this->category->id])
        ->and($parcels->pluck('notes')->unique()->all())->toBe(['Troca de peças'])
        ->and($parcels->pluck('tags')->unique()->values()->all())->toBe([['carro']])
        ->and($parcels->pluck('paid_by')->unique()->all())->toBe([$this->partner->id])
        ->and($parcels->firstWhere('id', $transaction->id))->not->toBeNull();
});

it('valida número de parcelas e parcela atual', function () {
    $transaction = ($this->spend)();

    expect(fn () => ($this->convert)($transaction, 1))->toThrow(ValidationException::class)
        ->and(fn () => ($this->convert)($transaction, 73))->toThrow(ValidationException::class)
        ->and(fn () => ($this->convert)($transaction, 3, 4))->toThrow(ValidationException::class, 'parcela atual')
        ->and(InstallmentGroup::count())->toBe(0);
});

it('só lançamento de despesa em cartão, avulso', function () {
    $checking = Account::factory()->ownedBy($this->user)->create();
    $inChecking = app(CreateTransaction::class)->execute($this->user, [
        'account_id' => $checking->id, 'category_id' => $this->category->id, 'amount' => 1000, 'date' => '2026-09-10', 'description' => 'x',
    ]);
    $refund = ($this->spend)(['is_refund' => true]);
    $income = ($this->spend)(['category_id' => $this->income->id]);
    $parcel = Transaction::where('installment_group_id', app(CreateInstallmentPurchase::class)->execute($this->user, [
        'account_id' => $this->card->id, 'category_id' => $this->category->id, 'amount' => 3000, 'installments' => 3,
        'date' => '2026-09-25', 'description' => 'TV',
    ])->id)->first();

    expect(fn () => ($this->convert)($inChecking, 3))->toThrow(ValidationException::class, 'cartão de crédito')
        ->and(fn () => ($this->convert)($refund, 3))->toThrow(ValidationException::class, 'Só despesas')
        ->and(fn () => ($this->convert)($income, 3))->toThrow(ValidationException::class, 'Só despesas')
        ->and(fn () => ($this->convert)($parcel, 3))->toThrow(ValidationException::class, 'não pode virar');
});

it('não converte se o lançamento ou uma fatura seguinte já está paga', function () {
    $card = CreditCard::where('account_id', $this->card->id)->sole();
    $transaction = ($this->spend)();
    app(AssignTransactionToInvoice::class)->invoiceFor($card, Carbon::parse('2026-12-01'))->forceFill(['paid_at' => now()])->save();

    expect(fn () => ($this->convert)($transaction, 3))->toThrow(ValidationException::class, '12/2026 já está paga')
        ->and(InstallmentGroup::count())->toBe(0)
        ->and($transaction->fresh()->installment_group_id)->toBeNull()
        ->and(Transaction::count())->toBe(1);

    $transaction->invoice->forceFill(['paid_at' => now()])->save();

    expect(fn () => ($this->convert)($transaction->fresh(), 2))->toThrow(ValidationException::class, 'fatura paga');
});

it('visibilidade: cartão pessoal só o dono converte; compartilhado, qualquer um do lar', function () {
    $private = ($this->spend)();

    expect(fn () => ($this->convert)($private, 3, actor: $this->partner))->toThrow(ValidationException::class, 'Sem acesso');

    $shared = ($this->makeCard)($this->user, 'shared');
    $onShared = ($this->spend)(['account_id' => $shared->id]);

    expect(($this->convert)($onShared, 2, actor: $this->partner)->installments)->toBe(2);

    $this->actingAs($this->partner);
    Livewire::test(ListTransactions::class)->assertCanNotSeeTableRecords([$private]);
});

it('converte pela lista e pela tela de edição', function () {
    $this->actingAs($this->user);
    $fromList = ($this->spend)();
    $fromEdit = ($this->spend)(['description' => 'Pneus']);

    Livewire::test(ListTransactions::class)
        ->assertTableActionVisible('convertToInstallments', $fromList)
        ->callTableAction('convertToInstallments', $fromList, ['installments' => 6, 'current' => 1])
        ->assertHasNoTableActionErrors();

    expect(Transaction::where('installment_group_id', $fromList->fresh()->installment_group_id)->count())->toBe(6);

    Livewire::test(ListTransactions::class)->assertTableActionHidden('convertToInstallments', $fromList->fresh());

    Livewire::test(EditTransaction::class, ['record' => $fromEdit->id])
        ->callAction('convertToInstallments', ['installments' => 3, 'current' => 2])
        ->assertHasNoActionErrors()
        ->assertRedirect(ListTransactions::getUrl());

    expect($fromEdit->fresh()->description)->toBe('Pneus (2/3)');
});
