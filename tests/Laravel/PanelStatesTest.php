<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\Panel\PanelRoutes;
use Shirahcan\AiClient\Laravel\Panel\PanelStateChanged;
use Shirahcan\AiClient\Laravel\Panel\PanelStates;

/**
 * The assistant panel's open state on the ACCOUNT (1.104.0).
 *
 * ⚠ WHAT THIS GUARDS: one person's choice never shows for another (switching account or impersonating starts from
 * that account's own state); no row reads as closed; every change is pushed on the person's own channel with the
 * session that made it; and the table exists only when the product publishes it.
 */
class PanelStatesTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
    }

    public function test_the_table_is_not_created_unless_the_product_publishes_it(): void
    {
        $this->artisan('migrate')->run();

        $this->assertFalse(Schema::hasTable(PanelStates::TABLE));
    }

    public function test_each_account_has_its_own_state_and_a_change_is_pushed_on_its_own_channel(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Event::fake([PanelStateChanged::class]);
        $states = new PanelStates;

        $this->assertFalse($states->for('user-a')['open'], 'never chosen reads as closed');

        $states->set('user-a', true, 'tab-1');

        $this->assertTrue($states->for('user-a')['open']);
        $this->assertFalse($states->for('user-b')['open'], 'another account never inherits it');
        Event::assertDispatched(PanelStateChanged::class, function (PanelStateChanged $e) {
            return $e->userRef === 'user-a' && $e->open === true && $e->origin === 'tab-1'
                && $e->broadcastOn()[0]->name === 'private-user.user-a'
                && $e->broadcastAs() === 'ai.panel.state'
                && $e->broadcastWith()['open'] === true;
        });

        $states->set('user-a', false);
        $this->assertFalse($states->for('user-a')['open']);
    }

    public function test_the_routes_serve_only_the_signed_in_person(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Event::fake([PanelStateChanged::class]);
        Route::middleware('api')->prefix('api')->group(fn () => PanelRoutes::mount());

        $this->getJson('/api/ai/panel-state')->assertStatus(401);

        $user = new \Illuminate\Foundation\Auth\User;
        $user->forceFill(['id' => 'person-1']);
        $this->actingAs($user)->putJson('/api/ai/panel-state', ['open' => true, 'origin' => 'tab-9'])
            ->assertOk()->assertJsonPath('data.open', true);
        $this->actingAs($user)->getJson('/api/ai/panel-state')->assertOk()->assertJsonPath('data.open', true);
        $this->actingAs($user)->putJson('/api/ai/panel-state', ['open' => 'maybe'])->assertStatus(422);
    }
}
