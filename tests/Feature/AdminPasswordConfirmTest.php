<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPasswordConfirmTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_requires_recent_password_confirm(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        $this->actingAs($admin)
            ->from(route('users.index'))
            ->post(route('users.reset-password', $user))
            ->assertRedirect(route('password.confirm'));

        $this->assertSame($user->getAuthPassword(), $user->fresh()->getAuthPassword());
    }
}
