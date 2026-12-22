<?php

namespace Tests\Feature\Deals;

use App\Http\Controllers\DealController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** First step of a batched deal bulk update: which deals the run covers, and who may ask. */
class DealBulkResolveIdsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('permission_types', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('user_permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('permission_id');
            $table->unsignedInteger('permission_type_id');
        });
        DB::table('permissions')->insert(['id' => 1, 'name' => 'edit_deals']);

        $actor = new User;
        $actor->id = 1;
        session(['user' => $actor, 'user_roles' => ['employee']]);
    }

    protected function tearDown(): void
    {
        foreach (['user_permissions', 'permission_types', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_it_returns_the_ids_the_run_covers(): void
    {
        $this->grantEditDeals('all');

        $response = $this->resolveIds('4,7,9');

        $this->assertSame('success', $response['status']);
        $this->assertSame([4, 7, 9], $response['ids']);
        $this->assertSame(0, $response['skipped_count']);
    }

    public function test_it_is_refused_without_edit_deals_all(): void
    {
        $this->grantEditDeals('owned');

        try {
            $this->resolveIds('4,7,9');
            $this->fail('Expected a 403.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_an_empty_selection_says_so_instead_of_starting_a_run(): void
    {
        $this->grantEditDeals('all');

        $response = $this->resolveIds('');

        $this->assertSame('fail', $response['status']);
        $this->assertSame(__('messages.noDealsMatchSelection'), $response['message']);
        foreach (['eng', 'de', 'tr', 'ru'] as $locale) {
            $this->assertNotEmpty((require lang_path("{$locale}/messages.php"))['noDealsMatchSelection'] ?? null, $locale);
        }
    }

    private function grantEditDeals(string $scope): void
    {
        DB::table('permission_types')->insert(['id' => 1, 'name' => $scope]);
        DB::table('user_permissions')->insert(['user_id' => 1, 'permission_id' => 1, 'permission_type_id' => 1]);
    }

    /** @return array<string, mixed> */
    private function resolveIds(string $rowIds): array
    {
        return app(DealController::class)->applyQuickAction(
            Request::create('/deals/apply-quick-action', 'POST', [
                'action_type' => 'resolve_ids',
                'for_action' => 'bulk_update',
                'row_ids' => $rowIds,
            ])
        );
    }
}
