<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Formulário do Google Forms (lançar fora de casa) e a planilha de respostas, criados pelo app.
        Schema::table('google_connections', function (Blueprint $table) {
            $table->string('offline_form_id')->nullable();
            $table->string('offline_spreadsheet_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('google_connections', function (Blueprint $table) {
            $table->dropColumn(['offline_form_id', 'offline_spreadsheet_id']);
        });
    }
};
