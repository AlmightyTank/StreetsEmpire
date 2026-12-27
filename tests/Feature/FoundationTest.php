<?php
declare(strict_types=1);
namespace Tests\Feature;
use Tests\TestCase;
final class FoundationTest extends TestCase
{
    public function test_unbuilt_pages_do_not_exist(): void
    {
        foreach (['/forgot-password','/reset-password','/attack','/rounds','/bank'] as $route) {
            $this->get($route)->assertNotFound();
            $this->post($route)->assertNotFound();
        }
    }
    public function test_liveness(): void { $this->get('/up')->assertOk(); }
}
