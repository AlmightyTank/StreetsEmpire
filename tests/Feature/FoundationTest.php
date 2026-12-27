<?php
declare(strict_types=1);
namespace Tests\Feature;
use Tests\TestCase;
final class FoundationTest extends TestCase
{
    public function test_home_is_read_only_and_closed(): void
    {
        $this->get('/')->assertOk()->assertSee('Gameplay, account registration and competitive rounds are not available.')
            ->assertSee('Version v'.trim((string) file_get_contents(base_path('VERSION'))))
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (['/register','/login','/logout','/forgot-password','/reset-password','/account','/attack','/rounds'] as $route) {
            $this->get($route)->assertNotFound();
            $this->post($route)->assertNotFound();
        }
    }
    public function test_liveness(): void { $this->get('/up')->assertOk(); }
}
