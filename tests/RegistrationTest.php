<?php

declare(strict_types=1);

namespace Kaveh\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Public /kaveh/register is a takeover path once a dashboard already has users.
 * First-user bootstrap stays open; later visitors get 404 unless the host opts in.
 */
final class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('kaveh.server.user_model', RegistrationTestUser::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->timestamps();
            });
        }
    }

    public function test_register_is_open_when_no_users_exist(): void
    {
        $this->get('/kaveh/register')->assertOk();
    }

    public function test_register_is_closed_after_the_first_user_exists(): void
    {
        RegistrationTestUser::query()->create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => bcrypt('secret-password'),
        ]);

        $this->get('/kaveh/register')->assertNotFound();
        $this->post('/kaveh/register', [
            'name' => 'Intruder',
            'email' => 'intruder@example.com',
            'organization' => 'Evil',
            'password' => 'password1',
            'password_confirmation' => 'password1',
        ])->assertNotFound();

        $this->assertSame(1, RegistrationTestUser::query()->count());
    }

    public function test_register_stays_open_when_the_host_opts_in(): void
    {
        config(['kaveh.server.allow_registration' => true]);

        RegistrationTestUser::query()->create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => bcrypt('secret-password'),
        ]);

        $this->get('/kaveh/register')->assertOk();
    }
}

final class RegistrationTestUser extends \Illuminate\Foundation\Auth\User
{
    protected $table = 'users';

    protected $guarded = [];
}
