<?php

declare(strict_types=1);

namespace Tests\Feature\Panel;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The panel creates orders, moves money and can wipe the sandbox, so the gate
 * in front of it fails closed rather than open.
 */
class PanelAuthTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_panel_redirects_to_the_login_form(): void
    {
        config(['panel.password' => 'letmein']);

        $this->get('/panel')->assertRedirect(route('panel.login'));
    }

    #[Test]
    public function without_a_password_configured_the_panel_refuses_to_serve_itself_publicly(): void
    {
        config(['panel.password' => '', 'app.url' => 'https://something.app.github.dev']);
        $this->app['env'] = 'local';

        // "local environment" is not evidence that only the developer can reach
        // us — a forwarded Codespaces port is public and still says local.
        $this->get('/panel')->assertForbidden();
    }

    #[Test]
    public function it_stays_open_on_a_developer_machine_with_no_password(): void
    {
        config(['panel.password' => '', 'app.url' => 'http://localhost:8080']);
        $this->app['env'] = 'local';

        $this->get('/panel')->assertSuccessful();
    }

    #[Test]
    public function a_wrong_password_is_rejected(): void
    {
        config(['panel.password' => 'letmein']);

        $this->post('/panel/login', ['password' => 'nope'])
            ->assertSessionHasErrors('password');

        $this->get('/panel')->assertRedirect(route('panel.login'));
    }

    #[Test]
    public function the_right_password_opens_the_panel(): void
    {
        config(['panel.password' => 'letmein']);

        $this->post('/panel/login', ['password' => 'letmein'])
            ->assertRedirect(route('panel.index'));

        $this->get('/panel')->assertSuccessful();
    }

    #[Test]
    public function logging_out_closes_it_again(): void
    {
        config(['panel.password' => 'letmein']);

        $this->post('/panel/login', ['password' => 'letmein']);
        $this->post('/panel/logout')->assertRedirect(route('panel.login'));

        $this->get('/panel')->assertRedirect(route('panel.login'));
    }

    #[Test]
    public function an_empty_configured_password_never_matches(): void
    {
        // The dangerous shape: PANEL_PASSWORD left blank in a deployed .env,
        // and someone submits a blank password. It must not open anything.
        config(['panel.password' => '']);
        $this->app['env'] = 'production';

        $this->post('/panel/login', ['password' => 'anything']);

        $this->assertNotTrue(session(config('panel.session_key')));
        $this->get('/panel')->assertForbidden();
    }

    #[Test]
    public function the_api_and_webhooks_are_not_behind_the_panel_password(): void
    {
        config(['panel.password' => 'letmein']);

        // Providers cannot log in; locking the webhook endpoints behind the
        // panel gate would silently break every delivery.
        $this->getJson('/api/reports/revenue')->assertSuccessful();
        $this->postJson('/webhooks/stripe', ['id' => 'evt_x'])->assertStatus(400);
    }
}
