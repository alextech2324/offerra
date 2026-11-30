<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityAuditLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_login_is_recorded(): void
    {
        User::factory()->create([
            'email' => 'vol@example.com',
            'password' => 'correct-horse',
        ]);

        $this->from('/login')->post('/login', [
            'email' => 'vol@example.com',
            'password' => 'wrong-password',
        ])->assertRedirect('/login');

        $this->assertDatabaseHas('security_events', [
            'event' => 'login_failed',
            'email' => 'vol@example.com',
        ]);
        $this->assertSame(1, SecurityEvent::query()->count());
    }
}
