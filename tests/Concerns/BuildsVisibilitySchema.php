<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait BuildsVisibilitySchema
{
    protected function buildVisibilitySchema(): void
    {
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        Config::set('cache.default', 'array');

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->dropVisibilitySchema();

        Schema::create('companies', function (Blueprint $table) {
            $table->increments('id');
            $table->string('company_name')->nullable();
            $table->string('date_format')->nullable();
        });

        DB::table('companies')->insert([
            'id' => 1,
            'company_name' => 'Test Co',
            'date_format' => 'Y-m-d',
        ]);

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('active');
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('lead_owner')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->string('client_name')->nullable();
            $table->unsignedInteger('referred_by_agent_id')->nullable();
            $table->softDeletes(); // Lead uses SoftDeletes; append-only for T03 queries
        });

        Schema::create('lead_agents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('user_id')->nullable();
        });

        Schema::create('deals', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            $table->unsignedInteger('agent_id')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->string('name')->nullable();
        });

        Schema::create('deal_participants', function (Blueprint $table) {
            $table->unsignedInteger('deal_id');
            $table->unsignedInteger('user_id');
        });

        Schema::create('deal_watchers', function (Blueprint $table) {
            $table->unsignedInteger('deal_id');
            $table->unsignedInteger('user_id');
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->string('heading')->nullable();
            $table->softDeletes(); // Task uses SoftDeletes; append-only for T05
        });

        Schema::create('task_users', function (Blueprint $table) {
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
        });

        Schema::create('taskables', function (Blueprint $table) {
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('taskable_id');
            $table->string('taskable_type');
        });

        Schema::create('lead_follow_up', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('deal_id')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->unsignedInteger('host_id')->nullable();
            $table->json('participants')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('next_follow_up_date')->nullable();
        });

        Schema::create('lead_relationship_managers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('lead_id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('assigned_by')->nullable();
            $table->string('source', 20)->default('manual');
            $table->boolean('can_see_commission')->default(true);
            $table->timestamps();
        });

        Schema::create('agent_teams', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->string('name');
            foreach (['leads', 'deals', 'tasks', 'calls', 'meetings'] as $e) {
                $table->string($e.'_level', 10)->default('hidden');
            }
            $table->unsignedInteger('added_by')->nullable();
            $table->unsignedInteger('last_updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('agent_team_members', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('team_id');
            $table->unsignedInteger('user_id');
            $table->string('role', 10)->default('member');
            foreach (['leads', 'deals', 'tasks', 'calls', 'meetings'] as $e) {
                $table->string($e.'_level', 10)->nullable();
            }
            $table->timestamps();
        });
    }

    protected function dropVisibilitySchema(): void
    {
        foreach ([
            'agent_team_members',
            'agent_teams',
            'lead_relationship_managers',
            'lead_follow_up',
            'taskables',
            'task_users',
            'tasks',
            'deal_watchers',
            'deal_participants',
            'deals',
            'lead_agents',
            'leads',
            'users',
            'companies',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
