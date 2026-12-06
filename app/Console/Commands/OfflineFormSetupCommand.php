<?php

namespace App\Console\Commands;

use App\Domain\OfflineEntries\SetupOfflineForm;
use App\Models\GoogleConnection;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class OfflineFormSetupCommand extends Command
{
    protected $signature = 'app:offline-form:setup {--household= : Id do lar (obrigatório se houver mais de um lar com Google conectado)} {--replace : Cria outro formulário no lugar do atual}';

    protected $description = 'Cria no Google o formulário para lançar fora de casa e a planilha de respostas';

    public function handle(SetupOfflineForm $setup): int
    {
        $connections = GoogleConnection::withoutGlobalScopes()
            ->when($this->option('household'), fn ($query, $id) => $query->where('household_id', (int) $id))
            ->get();

        if ($connections->count() !== 1) {
            $this->error($connections->isEmpty()
                ? 'Nenhum lar com o Google conectado (conecte em Configurações → Google Drive).'
                : 'Há mais de um lar com o Google conectado: informe --household=<id>.');

            return self::FAILURE;
        }

        try {
            $created = $setup->execute($connections->first(), (bool) $this->option('replace'));
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Falha ao criar no Google: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Formulário e planilha criados.');
        $this->line('Link para responder (guarde no celular): '.$created['form_url']);
        $this->line('Editar o formulário: '.$created['edit_url']);
        $this->line('Planilha de respostas: '.$created['spreadsheet_url']);
        $this->newLine();
        $this->warn('Falta um passo: abra o formulário para editar → Respostas → "Vincular ao Planilhas" → "Selecionar planilha existente" → escolha "'.SetupOfflineForm::TITLE.' (respostas)".');

        return self::SUCCESS;
    }
}
