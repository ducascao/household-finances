<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Contas e cartões escolhidos para o resumo do mês (null = todos os visíveis, como antes).
        Schema::table('report_emails', function (Blueprint $table) {
            $table->json('accounts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('report_emails', function (Blueprint $table) {
            $table->dropColumn('accounts');
        });
    }
};
