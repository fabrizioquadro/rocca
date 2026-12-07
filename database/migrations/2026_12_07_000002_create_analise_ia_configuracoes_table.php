<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analise_ia_configuracoes', function (Blueprint $table) {
            $table->id();
            $table->string('provedor', 20)->default('openai');
            $table->longText('openai_api_key')->nullable();
            $table->longText('gemini_api_key')->nullable();
            $table->string('openai_model', 100)->default('gpt-6.2-astra');
            $table->string('gemini_model', 100)->default('gemini-3.8-flash');
            $table->longText('prompt_sistema')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analise_ia_configuracoes');
    }
};
