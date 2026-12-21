<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('queue.failed.database'))->table(config('queue.failed.table'), function (Blueprint $table): void {
            $table->string('payload_mac', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(config('queue.failed.database'))->table(config('queue.failed.table'), function (Blueprint $table): void {
            $table->dropColumn('payload_mac');
        });
    }
};
