<?php

namespace Tests\Feature\Models;

use App\Models\Airport;
use App\Models\Infrastructure;
use App\Models\ProjectLocation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProjectLocationExpandedItemsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureCatalogTable('airports', fn (Blueprint $table) => $table->string('code')->nullable());
        $this->ensureCatalogTable('infrastructures', fn (Blueprint $table) => $table->string('icon')->nullable());
    }

    public function test_expanded_airports_use_display_label_and_catalog_image_fallback(): void
    {
        $airport = Airport::withoutGlobalScopes()->forceCreate([
            'company_id' => 1,
            'name' => 'paphos_international_airport',
            'label' => 'Paphos International Airport',
            'code' => 'PFO',
            'image_url' => 'https://cdn.example/catalog-pafos.png',
        ]);

        $location = new ProjectLocation([
            'airports' => [
                ['airport_id' => $airport->id, 'travelTimeInMin' => 34],
                ['airport_id' => $airport->id, 'travelTimeInMin' => 35, 'image' => 'https://cdn.example/override.png'],
            ],
        ]);

        $airports = $location->getExpandedAirports();

        $this->assertSame('Paphos International Airport', $airports[0]['name']);
        $this->assertSame('PFO', $airports[0]['code']);
        $this->assertSame('https://cdn.example/catalog-pafos.png', $airports[0]['image']);
        $this->assertSame('https://cdn.example/override.png', $airports[1]['image']);
    }

    public function test_expanded_infrastructure_uses_display_label_and_catalog_image_fallback(): void
    {
        $infrastructure = Infrastructure::withoutGlobalScopes()->forceCreate([
            'company_id' => 1,
            'name' => 'nearest_market',
            'label' => 'Nearest Market',
            'icon' => 'cart',
            'image_url' => 'https://cdn.example/catalog-market.png',
        ]);

        $location = new ProjectLocation([
            'infrastructure' => [
                ['infrastructure_id' => $infrastructure->id, 'travelTimeInMin' => 5],
                ['infrastructure_id' => $infrastructure->id, 'travelTimeInMin' => 6, 'image' => 'https://cdn.example/override.png'],
            ],
        ]);

        $items = $location->getExpandedInfrastructure();

        $this->assertSame('Nearest Market', $items[0]['name']);
        $this->assertSame('cart', $items[0]['icon']);
        $this->assertSame('https://cdn.example/catalog-market.png', $items[0]['image']);
        $this->assertSame('https://cdn.example/override.png', $items[1]['image']);
    }

    private function ensureCatalogTable(string $name, callable $extraColumns): void
    {
        if (Schema::hasTable($name)) {
            DB::table($name)->delete();

            return;
        }

        Schema::create($name, function (Blueprint $table) use ($extraColumns) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
            $table->string('name');
            $table->string('label')->nullable();
            $table->text('description')->nullable();
            $table->string('image_url')->nullable();
            $extraColumns($table);
            $table->timestamps();
        });
    }
}
