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
            $table->bigInteger('id')->primary();
            $table->string('name')->nullable();
            $table->text('token')->nullable();
            $table->text('secret')->nullable();
            $table->text('handlers')->nullable();
            $table->json('commands')->nullable();
            $table->string('types', 1000)->nullable();
            $table->json('params')->nullable();
            $table->timestamps();
        });
    }

    private function table(): string
    {
        return (app(PackageConfig::class)->string('database.table_prefix') ?? '') . 'max_bots';
    }
};
