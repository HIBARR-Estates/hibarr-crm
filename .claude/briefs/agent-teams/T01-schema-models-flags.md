# T01 — Schema, models, flags, permissions

**Depends on:** nothing. **Read first:** master brief §2, §5.

## Files
Create:
- `database/migrations/2026_12_01_000001_create_lead_relationship_managers_table.php`
- `database/migrations/2026_12_01_000002_create_agent_teams_tables.php`
- `database/migrations/2026_12_01_000003_add_agent_team_permissions.php`
- `app/Models/LeadRelationshipManager.php`, `app/Models/AgentTeam.php`, `app/Models/AgentTeamMember.php`
- `app/Enums/TeamVisibilityLevel.php` (code in master brief §4.1)
Edit:
- `config/features.php` — add `'crm.agent-teams'`, `'crm.lead-relationship-managers'` beside `'crm.team-dashboard'`
- `app/Models/Module.php` — add the two permissions in `MODULE_LIST`
- `app/Models/Lead.php` — add relation `relationshipManagers()`

## Steps

1. **Before writing any migration**, open `database/migrations/2026_08_21_113751_create_task_participants_table.php` and one migration of a `HasCompany` table (grep `company_id` in a 2026 migration) and copy the `company_id` column style exactly.

2. `lead_relationship_managers`:
```php
Schema::create('lead_relationship_managers', function (Blueprint $table) {
    $table->id();
    // company_id: copy the existing project style
    $table->unsignedInteger('lead_id');
    $table->unsignedInteger('user_id');
    $table->unsignedInteger('assigned_by')->nullable();
    $table->string('source', 20)->default('manual');           // manual|automation
    $table->boolean('can_see_commission')->default(true);       // automation sets false unless toggled
    $table->timestamps();
    $table->foreign('lead_id')->references('id')->on('leads')->onDelete('cascade');
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    $table->foreign('assigned_by')->references('id')->on('users')->onDelete('set null');
    $table->unique(['lead_id', 'user_id']);
    $table->index('user_id');
});
```
3. `agent_teams` + `agent_team_members` in one migration:
```php
Schema::create('agent_teams', function (Blueprint $table) {
    $table->id();
    // company_id
    $table->string('name');
    foreach (['leads','deals','tasks','calls','meetings'] as $e) {
        $table->string($e.'_level', 10)->default('hidden');     // hidden|view|manage
    }
    $table->unsignedInteger('added_by')->nullable();
    $table->unsignedInteger('last_updated_by')->nullable();
    $table->timestamps();
});
Schema::create('agent_team_members', function (Blueprint $table) {
    $table->id();
    // company_id
    $table->unsignedBigInteger('team_id');
    $table->unsignedInteger('user_id');
    $table->string('role', 10)->default('member');               // lead|member
    foreach (['leads','deals','tasks','calls','meetings'] as $e) {
        $table->string($e.'_level', 10)->nullable();             // null = inherit team default
    }
    $table->timestamps();
    $table->foreign('team_id')->references('id')->on('agent_teams')->onDelete('cascade');
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    $table->unique(['company_id', 'user_id']);                   // ONE team per user
    $table->index(['team_id', 'role']);
});
```
   If `company_id` in this project is not a plain unsignedInteger, follow the project style in both tables and in the unique index.

4. Models: `LeadRelationshipManager` (belongsTo `lead`, `user` — `User` with `->withoutGlobalScope(ActiveScope::class)` like `LeadAgent::user()`, `assignedByUser`), `AgentTeam` (hasMany `members`; `casts` each `*_level` to `TeamVisibilityLevel`), `AgentTeamMember` (belongsTo `team`, `user` same way; casts: each `*_level` to `TeamVisibilityLevel`, nullable). `Lead::relationshipManagers(): BelongsToMany(User::class,'lead_relationship_managers','lead_id','user_id')->withPivot(['source','can_see_commission','assigned_by'])->withTimestamps()`.

5. Permissions: add to `Module::MODULE_LIST` under the same module used by lead settings (find where `view_lead` lives; shape = the `view_team_dashboard` entry, `Permission::ALL_NONE`, `is_custom => 1`): `manage_agent_teams`, `manage_lead_relationship_managers`. Backfill migration: copy `2026_09_05_000001_add_team_dashboard_permission.php`, change `PERMISSION` constant(s) (loop over both), module name = the module you used, `ROLES = ['admin','sales-manager','leadership']`.

6. Flags: add the two strings to `config/features.php`.

## Tests
`tests/Unit/Visibility/TeamVisibilityLevelTest.php`: for each level × `Ability` assert `allows()` table: Hidden→(V:no,M:no,O:no), View→(yes,no,no), Manage→(yes,yes,no).

## Done when
```bash
vendor/bin/pint app/Models/AgentTeam.php app/Models/AgentTeamMember.php app/Models/LeadRelationshipManager.php app/Enums/TeamVisibilityLevel.php
php artisan test tests/Unit/Visibility/TeamVisibilityLevelTest.php
php artisan migrate --pretend   # shows SQL for the 3 new migrations, no errors
```

## STOP AND ASK if
`company_id` handling is ambiguous; the module for the new permissions can't be determined; `leads.id` is not int unsigned in the real schema.
