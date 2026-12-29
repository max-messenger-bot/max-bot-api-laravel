<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use MaxMessenger\Laravel\Support\PackageConfig;

return new class extends Migration {
    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists($this->table());
    }

    public function getConnection(): ?string
    {
        return app(PackageConfig::class)->string('database.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create($this->table(), static function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('bot_id');
            $table->string('update_type');
            $table->bigInteger('timestamp');
            $table->json('data');
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    private function table(): string
    {
        return (app(PackageConfig::class)->string('database.table_prefix') ?? '') . 'max_update_logs';
    }
};
