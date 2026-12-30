<?php

namespace Tests\Unit\Meetings;

use App\Models\DealFollowUp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * My calendar's meetings: those on deals whose lead agent is me. The lead
 * agent belongs to the deal; asking a lead for one failed the whole calendar.
 */
class PersonalCalendarFollowUpsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('lead_agents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
        });
        Schema::create('deals', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('agent_id')->nullable();
        });
        Schema::create('lead_follow_up', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('lead_id')->nullable();
            $table->unsignedBigInteger('deal_id')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('lead_follow_up');
        Schema::dropIfExists('deals');
        Schema::dropIfExists('lead_agents');
        parent::tearDown();
    }

    public function test_only_meetings_on_deals_i_am_lead_agent_of(): void
    {
        $mine = DB::table('lead_agents')->insertGetId(['user_id' => 5]);
        $theirs = DB::table('lead_agents')->insertGetId(['user_id' => 6]);
        $myDeal = DB::table('deals')->insertGetId(['agent_id' => $mine]);
        $theirDeal = DB::table('deals')->insertGetId(['agent_id' => $theirs]);

        $onMyDeal = DB::table('lead_follow_up')->insertGetId(['deal_id' => $myDeal, 'lead_id' => 1]);
        DB::table('lead_follow_up')->insert(['deal_id' => $theirDeal, 'lead_id' => 1]);
        DB::table('lead_follow_up')->insert(['deal_id' => null, 'lead_id' => 1]);

        $ids = DealFollowUp::query()->onDealsLedBy(5)->pluck('id')->all();

        $this->assertSame([$onMyDeal], $ids);
    }
}
