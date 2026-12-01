<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Получает рассылки» в карточке клиента (голосовое Ирины 29.11.2026).
 *
 * В базе лежит дата отказа, а поле формы — аксессор `mailings_subscribed`,
 * которого нет в `attributesToArray()`. Карточка открывалась с выключенным
 * переключателем, и любое сохранение карточки отписывало клиента.
 */
class AdminMailingToggleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    }

    public function test_card_shows_subscribed_client_as_subscribed(): void
    {
        $client = User::factory()->create(['role' => UserRole::Client, 'mailings_opt_out_at' => null]);

        Livewire::test(EditUser::class, ['record' => $client->getKey()])
            ->assertSchemaStateSet(['mailings_subscribed' => true]);
    }

    public function test_card_shows_unsubscribed_client_as_unsubscribed(): void
    {
        $client = User::factory()->create(['role' => UserRole::Client]);
        $client->forceFill(['mailings_opt_out_at' => now()->subDay()])->save();

        Livewire::test(EditUser::class, ['record' => $client->getKey()])
            ->assertSchemaStateSet(['mailings_subscribed' => false]);
    }

    public function test_saving_card_without_touching_toggle_keeps_subscription(): void
    {
        $client = User::factory()->create(['role' => UserRole::Client, 'mailings_opt_out_at' => null]);

        Livewire::test(EditUser::class, ['record' => $client->getKey()])
            ->fillForm(['first_name' => 'Новое'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($client->fresh()->isSubscribedToMailings());
    }

    public function test_client_created_in_admin_is_subscribed_by_default(): void
    {
        Livewire::test(CreateUser::class)
            ->assertSchemaStateSet(['mailings_subscribed' => true])
            ->fillForm([
                'first_name' => 'Анна',
                'last_name' => 'Новая',
                'phone' => '+7 900 111-22-33',
                'role' => UserRole::Client->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = User::query()->where('last_name', 'Новая')->firstOrFail();
        $this->assertTrue($client->isSubscribedToMailings());
    }

    public function test_admin_can_turn_mailings_back_on_and_it_stays_on(): void
    {
        $client = User::factory()->create(['role' => UserRole::Client]);
        $client->forceFill(['mailings_opt_out_at' => now()->subDay()])->save();

        Livewire::test(EditUser::class, ['record' => $client->getKey()])
            ->fillForm(['mailings_subscribed' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($client->fresh()->isSubscribedToMailings());

        Livewire::test(EditUser::class, ['record' => $client->getKey()])
            ->assertSchemaStateSet(['mailings_subscribed' => true]);
    }
}
