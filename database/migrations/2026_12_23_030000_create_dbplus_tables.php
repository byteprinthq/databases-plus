<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Work that takes longer than one request: import, export, copy, empty.
        Schema::create('dbplus_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('database_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->string('name');
            $table->unsignedBigInteger('done')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->longText('about');
            $table->text('trouble')->nullable();
            $table->timestamps();
            $table->index(['database_id', 'status']);
            $table->index(['status', 'updated_at']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('database_id')->references('id')->on('databases')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        // What a person ran, only for that person. The text is encrypted.
        Schema::create('dbplus_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('database_id');
            $table->unsignedInteger('user_id');
            $table->longText('text');
            $table->char('mark', 64);
            $table->timestamp('created_at');
            $table->index(['database_id', 'user_id', 'id']);
            $table->foreign('database_id')->references('id')->on('databases')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dbplus_history');
        Schema::dropIfExists('dbplus_tasks');
        File::deleteDirectory(storage_path('app/databases-plus'));
    }
};
