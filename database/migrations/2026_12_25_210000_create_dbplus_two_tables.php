<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Hosts of the kinds the panel itself does not know.
        Schema::create('dbplus_hosts', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->string('name', 100);
            $table->string('host', 255);
            $table->unsignedInteger('port');
            $table->string('username', 128)->nullable();
            $table->text('password');
            $table->string('start', 64)->nullable();
            $table->string('tls', 8)->default('off');
            $table->text('ca')->nullable();
            // Null for every node. The number of a node that is gone fits no server.
            $table->unsignedInteger('node_id')->nullable();
            $table->unsignedInteger('most')->nullable();
            $table->unsignedInteger('connections')->default(20);
            $table->boolean('scripts')->default(false);
            $table->string('shown_host', 255)->nullable();
            $table->unsignedInteger('shown_port')->nullable();
            $table->boolean('enabled')->default(true);
            $table->json('checked')->nullable();
            $table->timestamps();
        });
        Schema::create('dbplus_bases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('host_id')->constrained('dbplus_hosts')->restrictOnDelete();
            // Null when the server is gone and what it left on the host is not cleared away yet.
            $table->unsignedInteger('server_id')->nullable();
            $table->string('kind', 16);
            $table->string('name', 64);
            $table->string('username', 64);
            $table->text('password');
            $table->timestamp('leaving_at')->nullable();
            $table->timestamps();
            $table->unique(['host_id', 'name']);
            $table->index(['server_id', 'kind']);
            $table->foreign('server_id')->references('id')->on('servers')->nullOnDelete();
        });
        // Work and past statements belong to a database of the panel or to one of ours.
        Schema::table('dbplus_tasks', function (Blueprint $table): void {
            $table->unsignedInteger('database_id')->nullable()->change();
            $table->foreignUuid('own_id')->nullable()->after('database_id')->constrained('dbplus_bases')->cascadeOnDelete();
            // For the kinds of work version 1 does not know: after going back it must not meet them.
            $table->unsignedInteger('panel_id')->nullable()->after('own_id');
            $table->index(['panel_id', 'status']);
            $table->foreign('panel_id')->references('id')->on('databases')->cascadeOnDelete();
        });
        Schema::table('dbplus_history', function (Blueprint $table): void {
            $table->unsignedInteger('database_id')->nullable()->change();
            $table->foreignUuid('own_id')->nullable()->after('database_id')->constrained('dbplus_bases')->cascadeOnDelete();
            $table->index(['own_id', 'user_id', 'id']);
        });
        // Size, rows and connections of every database, once an hour.
        Schema::create('dbplus_measures', function (Blueprint $table): void {
            $table->id();
            $this->base($table);
            $table->timestamp('at');
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('things')->nullable();
            $table->unsignedInteger('connections')->nullable();
            $table->string('mark', 64)->nullable();
            $table->index(['database_id', 'at']);
            $table->index(['own_id', 'at']);
            $table->index('at');
        });
        // A database that other servers of the same owner use as well.
        Schema::create('dbplus_shares', function (Blueprint $table): void {
            $table->id();
            $this->base($table);
            $table->unsignedInteger('server_id');
            $table->timestamp('created_at');
            $table->unique(['database_id', 'server_id']);
            $table->unique(['own_id', 'server_id']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        // Users of a database that may only read.
        Schema::create('dbplus_readers', function (Blueprint $table): void {
            $table->id();
            $this->base($table);
            $table->string('username', 64);
            $table->string('remote', 255)->nullable();
            $table->text('password');
            $table->timestamp('created_at');
        });
        // What still has to go from the hosts of the panel. It outlives server and database, so it hangs on neither.
        Schema::create('dbplus_left', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server');
            $table->unsignedInteger('database_id')->index();
            $table->unsignedInteger('host_id');
            $table->string('name', 64)->nullable();
            $table->string('username', 100);
            $table->string('remote', 255);
            $table->timestamps();
        });
        // Statements people keep under a name, for themselves or for everybody of the server who may run statements.
        Schema::create('dbplus_queries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id');
            $table->string('kind', 16);
            $table->string('name', 100);
            $table->boolean('shared')->default(false);
            $table->longText('text');
            $table->timestamps();
            $table->index(['server_id', 'kind']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::create('dbplus_plans', function (Blueprint $table): void {
            $table->id();
            $this->base($table);
            $table->string('every', 8);
            $table->unsignedTinyInteger('hour')->default(4);
            $table->unsignedTinyInteger('day')->default(1);
            $table->unsignedSmallInteger('keep')->default(7);
            $table->timestamp('next_at')->nullable();
            $table->index('next_at');
        });
        Schema::create('dbplus_copies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $this->base($table);
            $table->unsignedInteger('user_id')->nullable();
            $table->boolean('planned')->default(false);
            $table->boolean('locked')->default(false);
            $table->string('file', 160);
            $table->string('version', 32)->nullable();
            $table->json('left')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamp('created_at');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    /** One of the panel or one of ours. */
    private function base(Blueprint $table): void
    {
        $table->unsignedInteger('database_id')->nullable();
        $table->foreignUuid('own_id')->nullable()->constrained('dbplus_bases')->cascadeOnDelete();
        $table->foreign('database_id')->references('id')->on('databases')->cascadeOnDelete();
    }

    public function down(): void
    {
        foreach (['copies', 'plans', 'queries', 'left', 'readers', 'shares', 'measures'] as $name) {
            Schema::dropIfExists("dbplus_$name");
        }
        foreach (['dbplus_history', 'dbplus_tasks'] as $name) {
            DB::table($name)->whereNull('database_id')->delete();
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropForeign(['own_id']);
                if ($name === 'dbplus_history') {
                    $table->dropIndex(['own_id', 'user_id', 'id']);
                } else {
                    $table->dropForeign(['panel_id']);
                    $table->dropIndex(['panel_id', 'status']);
                    $table->dropColumn('panel_id');
                }
                $table->dropColumn('own_id');
            });
        }
        Schema::dropIfExists('dbplus_bases');
        Schema::dropIfExists('dbplus_hosts');
    }
};
