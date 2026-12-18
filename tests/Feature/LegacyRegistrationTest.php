<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LegacyRegistrationTest extends TestCase
{
    /** @dataProvider registrationEntrypoints */
    public function test_registration_page_redirects_to_the_new_homepage(string $path, array $server): void
    {
        config(['invite_limited' => true]);

        foreach (['GET', 'HEAD'] as $method) {
            foreach (['', '?invite_code_from=example&ref=%2Flogin'] as $query) {
                $this->call($method, $path . $query, [], [], [], $server)
                    ->assertStatus(302)
                    ->assertHeader('Location', 'https://poemwiki.com/');
            }
        }
    }

    /** @dataProvider registrationEntrypoints */
    public function test_legacy_registration_submissions_are_rejected(string $path, array $server): void
    {
        Event::fake([Registered::class]);
        Notification::fake();
        Mail::fake();
        config(['invite_limited' => false]);

        $this->call('POST', $path . '?invite_code_from=example', [
            'name'                  => 'Example User',
            'email'                 => 'legacy-register@example.test',
            'password'              => 'example-password',
            'password_confirmation' => 'example-password',
            'captcha'               => 'example',
        ], [], [], $server)
            ->assertStatus(405)
            ->assertHeaderMissing('Location');

        $this->assertGuest();
        Event::assertNotDispatched(Registered::class);
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_the_named_registration_route_still_resolves(): void
    {
        $this->assertSame('/register', route('register', [], false));
    }

    public function test_a_post_with_a_method_override_is_not_redirected(): void
    {
        $this->post('/register', ['_method' => 'GET'])
            ->assertStatus(405)
            ->assertHeaderMissing('Location');
    }

    public function test_authenticated_users_follow_the_same_registration_redirect(): void
    {
        $this->actingAs(new User(['name' => 'Example User']));

        $this->get('/register?invite_code_from=example')
            ->assertRedirect('https://poemwiki.com/');
    }

    public function registrationEntrypoints(): array
    {
        return [
            'canonical'           => ['/register', []],
            'trailing slash'      => ['/register/', []],
            'explicit index.php'  => ['/index.php/register', []],
            'front controller'    => ['/index.php/register', [
                'SCRIPT_FILENAME' => '/var/www/public/index.php',
                'SCRIPT_NAME'     => '/index.php',
                'PHP_SELF'        => '/index.php/register',
            ]],
        ];
    }
}
