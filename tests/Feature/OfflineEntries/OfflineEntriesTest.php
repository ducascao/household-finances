<?php

use App\Contracts\OfflineEntryForm;
use App\Domain\Accounts\CreateAccount;
use App\Domain\OfflineEntries\OfflineEntryParser;
use App\Domain\OfflineEntries\SetupOfflineForm;
use App\Domain\OfflineEntries\SyncOfflineEntries;
use App\Models\Account;
use App\Models\Category;
use App\Models\GoogleConnection;
use App\Models\Household;
use App\Models\InstallmentGroup;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Fakes\FakeOfflineEntryForm;

beforeEach(function () {
    Carbon::setTestNow('2026-12-06 15:00:00');

    $this->fake = new FakeOfflineEntryForm;
    app()->instance(OfflineEntryForm::class, $this->fake);

    $this->household = Household::factory()->create();
    $this->eduardo = User::factory()->withTwoFactor()->inHousehold($this->household)->create(['email' => 'eduardo@example.com']);
    $this->partner = User::factory()->withTwoFactor()->inHousehold($this->household)->create(['email' => 'parceira@example.com']);

    $this->market = Category::factory()->expense()->create(['household_id' => $this->household->id, 'name' => 'Mercado']);
    $this->salary = Category::factory()->income()->create(['household_id' => $this->household->id, 'name' => 'Salário']);

    $this->checking = Account::factory()->ownedBy($this->eduardo)->create(['name' => 'Conta Eduardo']);
    $this->partnerPrivate = Account::factory()->ownedBy($this->partner)->create(['name' => 'Conta Parceira']);
    $this->shared = Account::factory()->ownedBy($this->partner)->create(['name' => 'Conta da Casa', 'visibility' => 'shared']);
    $this->card = app(CreateAccount::class)->execute($this->eduardo, [
        'name' => 'Cartão', 'type' => 'credit_card', 'visibility' => 'private', 'currency' => 'BRL',
        'card_closing_day' => 25, 'card_due_day' => 5, 'card_limit' => 500000,
    ]);

    $this->connection = GoogleConnection::withoutGlobalScopes()->forceCreate([
        'household_id' => $this->household->id, 'email' => 'casa@gmail.com', 'refresh_token' => 'token',
        'root_folder' => 'Finanças', 'connected_by' => $this->eduardo->id,
        'offline_form_id' => 'form-1', 'offline_spreadsheet_id' => 'sheet-1',
    ]);

    $this->answers = fn (array $overrides = []) => [
        'Data' => '05/12/2026', 'Valor' => '45,90', 'Descrição' => 'Feira', 'Conta' => 'Conta Eduardo',
        'Categoria' => 'Mercado', 'Parcelas' => '', 'Observações' => '', ...$overrides,
    ];

    $this->sync = fn () => app(SyncOfflineEntries::class)->execute($this->connection->fresh());
});

it('importa a resposta como lançamento de quem respondeu e apaga a linha', function () {
    $row = $this->fake->add(($this->answers)(['Observações' => 'Barraca do Zé']));

    $result = ($this->sync)();
    $transaction = Transaction::sole();

    expect($result->imported)->toBe(1)
        ->and($this->fake->deleted)->toBe([$row->rowNumber])
        ->and($this->fake->errors)->toBe([])
        ->and($transaction->account_id)->toBe($this->checking->id)
        ->and($transaction->amount->getMinorAmount()->toInt())->toBe(-4590)
        ->and($transaction->date->toDateString())->toBe('2026-12-05')
        ->and($transaction->description)->toBe('Feira')
        ->and($transaction->notes)->toBe('Barraca do Zé')
        ->and($transaction->paid_by)->toBe($this->eduardo->id)
        ->and($transaction->household_id)->toBe($this->household->id)
        ->and($transaction->import_hash)->toBe($row->fingerprint());
});

it('receita entra positiva e data vazia vale o dia do envio', function () {
    $this->fake->add(($this->answers)(['Data' => '', 'Valor' => '1.234,56', 'Categoria' => 'Salário']), timestamp: '04/12/2026 22:10:05');

    ($this->sync)();
    $transaction = Transaction::sole();

    expect($transaction->amount->getMinorAmount()->toInt())->toBe(123456)
        ->and($transaction->date->toDateString())->toBe('2026-12-04');
});

it('com parcelas no cartão vira compra parcelada', function () {
    $this->fake->add(($this->answers)(['Conta' => 'Cartão', 'Valor' => '300', 'Parcelas' => '3', 'Descrição' => 'Tênis']));

    ($this->sync)();
    $group = InstallmentGroup::sole();
    $parcels = Transaction::where('installment_group_id', $group->id)->orderBy('installment_number')->get();

    expect($group->installments)->toBe(3)
        ->and($parcels->pluck('description')->all())->toBe(['Tênis (1/3)', 'Tênis (2/3)', 'Tênis (3/3)'])
        ->and($parcels->map(fn ($t) => $t->amount->getMinorAmount()->toInt())->all())->toBe([-10000, -10000, -10000])
        ->and($parcels[0]->import_hash)->not->toBeNull()
        ->and($this->fake->rows)->toBe([]);
});

it('linha com problema fica na planilha e o motivo vai para a aba de erros', function () {
    $bad = [
        $this->fake->add(($this->answers)(['Conta' => 'Conta Apagada'])),
        $this->fake->add(($this->answers)(['Categoria' => 'Lazer'])),
        $this->fake->add(($this->answers)(['Valor' => 'quarenta'])),
        $this->fake->add(($this->answers)(['Valor' => '-10'])),
        $this->fake->add(($this->answers)(['Data' => '31/02/2026'])),
        $this->fake->add(($this->answers)(['Parcelas' => '3'])),
        $this->fake->add(($this->answers)(['Descrição' => ''])),
    ];
    $good = $this->fake->add(($this->answers)());

    $result = ($this->sync)();

    expect($result->imported)->toBe(1)
        ->and($this->fake->deleted)->toBe([$good->rowNumber])
        ->and(count($this->fake->rows))->toBe(7)
        ->and(array_map(fn ($e) => $e['row']->rowNumber, $this->fake->errors))->toBe(array_map(fn ($r) => $r->rowNumber, $bad))
        ->and(array_column($this->fake->errors, 'error'))->sequence(
            fn ($e) => $e->toContain('Conta não encontrada'),
            fn ($e) => $e->toContain('Categoria não encontrada'),
            fn ($e) => $e->toContain('Valor inválido'),
            fn ($e) => $e->toContain('sem sinal'),
            fn ($e) => $e->toContain('Data inválida'),
            fn ($e) => $e->toContain('cartão de crédito'),
            fn ($e) => $e->toContain('descrição'),
        );
});

it('recusa e-mail de fora do lar', function () {
    User::factory()->withTwoFactor()->create(['email' => 'vizinho@example.com']);
    $this->fake->add(($this->answers)(), email: 'vizinho@example.com');
    $this->fake->add(($this->answers)(), email: '');

    $result = ($this->sync)();

    expect($result->imported)->toBe(0)
        ->and(Transaction::count())->toBe(0)
        ->and($result->errors)->toHaveCount(2)
        ->and($result->errors[0]['error'])->toContain('não é de um membro do lar');
});

it('o e-mail da conta Google conectada vale por quem conectou', function () {
    $this->fake->add(($this->answers)(), email: 'Casa@Gmail.com');

    ($this->sync)();

    expect(Transaction::sole()->paid_by)->toBe($this->eduardo->id);
});

it('não importa duas vezes se a linha não foi apagada', function () {
    $this->fake->add(($this->answers)());
    $this->fake->failDelete = true;

    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    expect(Transaction::count())->toBe(1);

    $this->fake->failDelete = false;
    $result = ($this->sync)();

    expect($result->imported)->toBe(0)
        ->and($result->duplicates)->toBe(1)
        ->and(Transaction::count())->toBe(1)
        ->and($this->fake->rows)->toBe([]);
});

it('duas compras iguais em envios diferentes são dois lançamentos', function () {
    $this->fake->add(($this->answers)(), timestamp: '06/12/2026 10:00:00');
    $this->fake->add(($this->answers)(), timestamp: '06/12/2026 10:05:00');

    expect(($this->sync)()->imported)->toBe(2)
        ->and(Transaction::count())->toBe(2);
});

it('visibilidade: conta pessoal de outra pessoa é recusada; compartilhada vale para os dois', function () {
    $this->fake->add(($this->answers)(['Conta' => 'Conta da Casa']), email: 'eduardo@example.com');
    $this->fake->add(($this->answers)(['Conta' => 'Conta da Casa']), email: 'parceira@example.com', timestamp: '06/12/2026 15:00:00');
    $this->fake->add(($this->answers)(['Conta' => 'Conta Eduardo']), email: 'parceira@example.com', timestamp: '06/12/2026 16:00:00');

    $result = ($this->sync)();

    expect($result->imported)->toBe(2)
        ->and(Transaction::where('account_id', $this->shared->id)->pluck('paid_by')->sort()->values()->all())
        ->toBe([$this->eduardo->id, $this->partner->id])
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]['error'])->toContain('Conta não encontrada');
});

it('lista no formulário só as contas ativas que quem conectou vê e todas as categorias', function () {
    $this->checking->forceFill(['archived_at' => now()])->save();

    ($this->sync)();

    expect($this->fake->options['accounts'])->toBe(['Cartão', 'Conta da Casa'])
        ->and($this->fake->options['categories'])->toBe(['Mercado', 'Salário']);
});

it('nomes repetidos ganham o id para não confundir', function () {
    $other = Account::factory()->ownedBy($this->eduardo)->create(['name' => 'Cartão']);

    ($this->sync)();

    expect($this->fake->options['accounts'])->toContain("Cartão (#{$this->card->id})", "Cartão (#{$other->id})");
});

it('sem vínculo com a planilha, avisa e não faz nada', function () {
    $this->fake->linked = false;
    $this->fake->add(($this->answers)());

    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'Vincular ao Planilhas')
        ->and(Transaction::count())->toBe(0);
});

it('setup cria formulário e planilha e guarda os ids; não recria sem --replace', function () {
    $this->connection->forceFill(['offline_form_id' => null, 'offline_spreadsheet_id' => null])->save();

    $created = app(SetupOfflineForm::class)->execute($this->connection->fresh());

    expect($created['form_url'])->toContain('viewform')
        ->and($this->connection->fresh()->offline_form_id)->toBe('form-1')
        ->and($this->fake->options['accounts'])->toBe(['Cartão', 'Conta da Casa', 'Conta Eduardo'])
        ->and(fn () => app(SetupOfflineForm::class)->execute($this->connection->fresh()))->toThrow(ValidationException::class, '--replace');

    app(SetupOfflineForm::class)->execute($this->connection->fresh(), replace: true);

    expect($this->connection->fresh()->offline_spreadsheet_id)->toBe('sheet-2');
});

it('comandos: sync sem formulário só avisa; com formulário importa e resume', function () {
    $this->fake->add(($this->answers)());

    $this->artisan('app:sync-offline-entries')
        ->expectsOutputToContain('1 importado(s), 0 já importado(s), 0 com erro')
        ->assertSuccessful();

    $this->connection->forceFill(['offline_form_id' => null])->save();

    $this->artisan('app:sync-offline-entries')->expectsOutputToContain('Nenhum formulário')->assertSuccessful();
    $this->artisan('app:offline-form:setup')->expectsOutputToContain('Vincular ao Planilhas')->assertSuccessful();
});

it('lê valores e datas nos formatos do celular', function (string $input, int $expected) {
    expect(OfflineEntryParser::amount($input))->toBe($expected);
})->with([
    ['45,90', 4590], ['1.234,56', 123456], ['1234,56', 123456], ['1234.56', 123456], ['R$ 12', 1200], ['0,5', 50],
]);

it('lê datas dd/mm/aaaa e aaaa-mm-dd', function () {
    expect(OfflineEntryParser::date('5/12/2026', '')->toDateString())->toBe('2026-12-05')
        ->and(OfflineEntryParser::date('2026-12-05', '')->toDateString())->toBe('2026-12-05')
        ->and(OfflineEntryParser::date('', '01/12/2026 08:00:00')->toDateString())->toBe('2026-12-01');
});
