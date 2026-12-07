<?php

use App\Domain\Accounts\CreateAccount;
use App\Domain\CreditCard\AssignTransactionToInvoice;
use App\Domain\CreditCard\CreateInstallmentPurchase;
use App\Domain\Household\CreateHousehold;
use App\Domain\Reports\Email\BuildFinancialReport;
use App\Domain\Reports\Email\SendFinancialReport;
use App\Domain\Transactions\CreateTransaction;
use App\Enums\ReportSection;
use App\Enums\ReportView;
use App\Filament\Pages\SendReport;
use App\Mail\FinancialReportMail;
use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\Invoice;
use App\Models\ReportEmail;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-10-23 10:00:00');
    Mail::fake();

    $household = app(CreateHousehold::class)->execute('Casa Exemplo', 'Eduardo', 'eduardo@example.com', 'senha-forte');
    $this->user = User::where('email', 'eduardo@example.com')->sole();
    $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $this->maria = User::factory()->withTwoFactor()->inHousehold($household)->create(['name' => 'Maria', 'email' => 'maria@example.com']);
    $this->market = Category::where('household_id', $household->id)->where('name', 'Mercado')->sole();

    $this->shared = Account::factory()->ownedBy($this->user)->shared()->create(['name' => 'Conjunta', 'initial_balance' => 100000]);
    $this->savings = Account::factory()->ownedBy($this->user)->shared()->create(['name' => 'Poupança da Casa', 'initial_balance' => 300000]);
    $this->mine = Account::factory()->ownedBy($this->user)->private()->create(['name' => 'Reserva do Eduardo', 'initial_balance' => 500000]);
    $this->hers = Account::factory()->ownedBy($this->maria)->private()->create(['name' => 'Conta da Maria', 'initial_balance' => 70000]);

    // Fecha dia 25, vence dia 5: compra em 10/10 cai na fatura de novembro.
    $card = fn (User $owner, string $name, string $visibility) => app(CreateAccount::class)->execute($owner, [
        'name' => $name, 'type' => 'credit_card', 'visibility' => $visibility, 'currency' => 'BRL',
        'card_closing_day' => 25, 'card_due_day' => 5, 'card_limit' => 500000,
    ]);
    $this->houseCard = $card($this->user, 'Cartão da Casa', 'shared');
    $this->myCard = $card($this->user, 'Cartão do Eduardo', 'private');
    $this->herCard = $card($this->maria, 'Cartão da Maria', 'private');

    $spend = fn (User $user, Account $account, int $amount, string $date) => app(CreateTransaction::class)->execute($user, [
        'account_id' => $account->id, 'category_id' => $this->market->id, 'amount' => $amount, 'date' => $date, 'description' => 'Compra',
    ]);

    // Cartão da Casa: outubro (paga) 50; novembro 100 + parcela 1/3 de 100; dezembro e janeiro só as parcelas.
    $spend($this->user, $this->houseCard, 5000, '2026-09-20');
    Invoice::where('credit_card_id', CreditCard::where('account_id', $this->houseCard->id)->value('id'))
        ->whereDate('reference_month', '2026-10-01')->sole()->forceFill(['paid_at' => now()])->save();
    $spend($this->user, $this->houseCard, 10000, '2026-10-10');
    app(CreateInstallmentPurchase::class)->execute($this->user, [
        'account_id' => $this->houseCard->id, 'category_id' => $this->market->id, 'amount' => 30000,
        'installments' => 3, 'date' => '2026-10-20', 'description' => 'Geladeira',
    ]);
    // Fatura futura sem lançamentos (zerada) não aparece.
    app(AssignTransactionToInvoice::class)->invoiceFor(CreditCard::where('account_id', $this->houseCard->id)->sole(), Carbon::parse('2027-03-01'));

    $spend($this->user, $this->myCard, 7700, '2026-10-12');
    $spend($this->maria, $this->herCard, 999, '2026-10-12');

    $this->actingAs($this->user);

    $this->build = fn (ReportView $view, ?array $ids) => app(BuildFinancialReport::class)
        ->execute($this->user, [ReportSection::MonthlySummary], $view, Carbon::parse('2026-10-01'), null, $ids);

    $this->send = fn (array $data): ReportEmail => app(SendFinancialReport::class)->execute($this->user, [
        'recipients' => ['maria@example.com'], 'sections' => ['monthly_summary'], 'view' => 'shared', 'month' => '2026-10',
        ...$data,
    ]);
});

it('faturas: a atual (mais antiga não paga) e as futuras com valor, sem a paga e sem a zerada', function () {
    $invoices = ($this->build)(ReportView::Shared, [$this->houseCard->id])->monthly['invoices'];

    expect($invoices)->toHaveCount(1)
        ->and($invoices[0]['card'])->toBe('Cartão da Casa')
        ->and($invoices[0]['total'])->toBe('R$ 400,00')
        ->and(array_map(fn (array $row) => [$row['month'], $row['due_date'], $row['status'], $row['amount'], $row['current']], $invoices[0]['invoices']))
        ->toBe([
            ['Novembro/2026', '05/11/2026', 'Aberta', 'R$ 200,00', true],
            ['Dezembro/2026', '05/12/2026', 'Aberta', 'R$ 100,00', false],
            ['Janeiro/2027', '05/01/2027', 'Aberta', 'R$ 100,00', false],
        ]);
});

it('fatura atual vencida aparece como vencida', function () {
    Carbon::setTestNow('2026-11-26 10:00:00');

    $rows = ($this->build)(ReportView::Shared, [$this->houseCard->id])->monthly['invoices'][0]['invoices'];

    expect($rows[0]['status'])->toBe('Vencida')
        ->and($rows[0]['overdue'])->toBeTrue()
        ->and($rows[1]['status'])->toBe('Fechada');
});

it('saldo projetado só com as contas escolhidas e nunca com cartão', function () {
    $monthly = ($this->build)(ReportView::Shared, [$this->savings->id, $this->houseCard->id])->monthly;

    expect(array_column($monthly['projection'], 'account'))->toBe(['Poupança da Casa'])
        ->and(array_column($monthly['invoices'], 'card'))->toBe(['Cartão da Casa']);

    $all = ($this->build)(ReportView::Shared, null)->monthly;

    expect(array_column($all['projection'], 'account'))->toBe(['Conjunta', 'Poupança da Casa'])
        ->and(array_column($all['invoices'], 'card'))->toBe(['Cartão da Casa']);
});

it('sem cartão escolhido não há seção de faturas no e-mail', function () {
    ($this->send)(['accounts' => [$this->shared->id]]);

    Mail::assertQueued(FinancialReportMail::class, fn (FinancialReportMail $mail): bool => ! str_contains($mail->render(), 'Faturas dos cartões')
        && str_contains($mail->render(), 'Saldo projetado no fim do mês'));
});

it('o e-mail traz as faturas antes do saldo projetado', function () {
    ($this->send)(['accounts' => [$this->shared->id, $this->houseCard->id]]);

    Mail::assertQueued(FinancialReportMail::class, function (FinancialReportMail $mail): bool {
        $html = $mail->render();

        return str_contains($html, 'Cartão da Casa')
            && str_contains($html, 'Total comprometido')
            && strpos($html, 'Faturas dos cartões') < strpos($html, 'Saldo projetado no fim do mês')
            && ! str_contains($html, 'Poupança da Casa');
    });
});

it('opções: "só o compartilhado" não traz nada pessoal; a visão completa traz as de quem envia, nunca as de outra pessoa', function () {
    $builder = app(BuildFinancialReport::class);

    expect($builder->accountOptions($this->user, ReportView::Shared))->toBe([
        $this->shared->id => 'Conjunta',
        $this->savings->id => 'Poupança da Casa',
        $this->houseCard->id => 'Cartão da Casa (cartão)',
    ])
        ->and(array_values($builder->accountOptions($this->user, ReportView::Mine)))->toBe([
            'Conjunta', 'Poupança da Casa', 'Reserva do Eduardo', 'Cartão da Casa (cartão)', 'Cartão do Eduardo (cartão)',
        ]);
});

it('recusa conta pessoal na visão compartilhada, conta de outra pessoa e lista vazia, sem enviar', function (Closure $accounts, string $view, string $message) {
    expect(fn () => ($this->send)(['view' => $view, 'accounts' => $accounts($this)]))->toThrow(ValidationException::class, $message);

    Mail::assertNothingQueued();
    expect(ReportEmail::count())->toBe(0);
})->with([
    'cartão pessoal no compartilhado' => [fn ($test) => [$test->shared->id, $test->myCard->id], 'shared', 'não pode aparecer'],
    'conta pessoal no compartilhado' => [fn ($test) => [$test->mine->id], 'shared', 'não pode aparecer'],
    'conta da Maria na visão completa' => [fn ($test) => [$test->hers->id], 'mine', 'não pode aparecer'],
    'cartão da Maria na visão completa' => [fn ($test) => [$test->herCard->id], 'mine', 'não pode aparecer'],
    'nenhuma conta' => [fn ($test) => [], 'shared', 'ao menos uma conta'],
]);

it('na visão completa mostra o cartão pessoal de quem envia', function () {
    $invoices = ($this->build)(ReportView::Mine, [$this->myCard->id])->monthly['invoices'];

    expect($invoices[0]['card'])->toBe('Cartão do Eduardo')
        ->and($invoices[0]['total'])->toBe('R$ 77,00');
});

it('registra as contas escolhidas; sem o resumo do mês não guarda contas', function () {
    $sent = ($this->send)(['accounts' => [$this->houseCard->id, $this->shared->id, $this->shared->id]]);
    $other = ($this->send)(['sections' => ['net_worth'], 'month' => null, 'accounts' => [$this->mine->id]]);

    expect($sent->fresh()->accounts)->toBe([$this->shared->id, $this->houseCard->id])
        ->and($other->fresh()->accounts)->toBeNull();
});

it('a tela oferece as contas da visão, marcadas, e envia só as escolhidas', function () {
    Livewire::test(SendReport::class)
        ->mountAction('send')
        ->assertActionDataSet(['accounts' => [$this->shared->id, $this->savings->id, $this->houseCard->id]])
        ->setActionData(['view' => 'mine'])
        ->assertActionDataSet(['accounts' => [$this->shared->id, $this->savings->id, $this->mine->id, $this->houseCard->id, $this->myCard->id]])
        ->setActionData(['members' => ['maria@example.com'], 'view' => 'mine', 'accounts' => [$this->myCard->id]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(ReportEmail::sole()->accounts)->toBe([$this->myCard->id]);
});
