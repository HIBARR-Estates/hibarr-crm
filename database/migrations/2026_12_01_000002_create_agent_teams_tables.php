<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_teams')) {
            Schema::create('agent_teams', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('company_id')->index();
                $table->string('name');
                foreach (['leads', 'deals', 'tasks', 'calls', 'meetings'] as $e) {
                    $table->string($e.'_level', 10)->default('hidden'); // hidden|view|manage
                }
                $table->unsignedInteger('added_by')->nullable();
                $table->unsignedInteger('last_updated_by')->nullable();
                $table->timestamps();

                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
                $table->foreign('added_by')->references('id')->on('users')->onDelete('set null');
                $table->foreign('last_updated_by')->references('id')->on('users')->onDelete('set null');
            });
        }

        if (! Schema::hasTable('agent_team_members')) {
            Schema::create('agent_team_members', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('company_id')->index();
                $table->unsignedBigInteger('team_id');
                $table->unsignedInteger('user_id');
                $table->string('role', 10)->default('member'); // lead|member
                foreach (['leads', 'deals', 'tasks', 'calls', 'meetings'] as $e) {
                    $table->string($e.'_level', 10)->nullable(); // null = inherit team default
                }
                $table->timestamps();

                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
                $table->foreign('team_id')->references('id')->on('agent_teams')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');

                $table->unique(['company_id', 'user_id']); // ONE team per user
                $table->index(['team_id', 'role']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_team_members');
        Schema::dropIfExists('agent_teams');
    }
};
