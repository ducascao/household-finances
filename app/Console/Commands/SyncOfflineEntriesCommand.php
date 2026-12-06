<?php

namespace App\Console\Commands;

use App\Domain\OfflineEntries\SyncOfflineEntries;
use App\Models\GoogleConnection;
use Illuminate\Console\Command;
use Throwable;

class SyncOfflineEntriesCommand extends Command
{
    protected $signature = 'app:sync-offline-entries';

    protected $description = 'Importa os lançamentos feitos pelo formulário do Google e os apaga da planilha';

    public function handle(SyncOfflineEntries $sync): int
    {
        $connections = GoogleConnection::withoutGlobalScopes()->whereNotNull('offline_form_id')->get();

        if ($connections->isEmpty()) {
            $this->line('Nenhum formulário configurado (app:offline-form:setup).');

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($connections as $connection) {
            try {
                $result = $sync->execute($connection);
            } catch (Throwable $e) {
                $this->error("Lar {$connection->household_id}: ".$e->getMessage());
                $failed = true;

                continue;
            }

            $this->info("Lar {$connection->household_id}: {$result->imported} importado(s), {$result->duplicates} já importado(s), ".count($result->errors).' com erro.');

            foreach ($result->errors as ['row' => $row, 'error' => $error]) {
                $this->warn("  Linha {$row->rowNumber} ({$row->timestamp}): {$error}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
