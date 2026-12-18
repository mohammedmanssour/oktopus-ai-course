<?php

namespace Tests\Feature\Broadcasting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Testing\TestResponse;
use Modules\Support\Events\SupportRequestBroadcast;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Who can listen to a broadcast channel of Oktopus. The fast tests have no broadcaster (`null`), and that one
 * authorizes nothing. So each test sets the Reverb broadcaster with a test secret and loads the channels again:
 * the authorization is a signature, and it needs no Reverb server.
 */
class ChannelsTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        require base_path('routes/channels.php');
    }

    #[Test]
    public function an_admin_with_an_admin_panel_token_listens_to_the_channel_of_that_admin(): void
    {
        $admin = $this->userWithRole(Role::Admin);

        $auth = $this->authorize($admin, "private-admins.{$admin->id}")->assertOk()->json('auth');

        $this->assertIsString($auth);
        $this->assertStringStartsWith('test-key:', $auth);
    }

    #[Test]
    public function an_admin_does_not_listen_to_the_channel_of_a_different_admin(): void
    {
        $other = $this->userWithRole(Role::Admin);

        $this->authorize($this->userWithRole(Role::Admin), "private-admins.{$other->id}")->assertForbidden();
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Admin])]
    #[TestWith([Channel::DriverApp, Role::Admin])]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    public function only_an_admin_with_an_admin_panel_token_listens_to_a_channel(Channel $channel, Role $role): void
    {
        $user = $this->userWithRole($role);

        $this->authorize($user, "private-admins.{$user->id}", $channel)->assertForbidden();
    }

    #[Test]
    public function a_guest_listens_to_no_channel(): void
    {
        $this->postJson('/api/admin/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-admins.1'])
            ->assertUnauthorized();
    }

    #[Test]
    public function a_channel_that_oktopus_does_not_have_is_refused(): void
    {
        $admin = $this->userWithRole(Role::Admin);

        $this->authorize($admin, 'private-riders.1')->assertForbidden();
    }

    #[Test]
    public function each_admin_with_an_admin_panel_token_listens_to_the_channel_of_the_admins(): void
    {
        foreach ([$this->userWithRole(Role::Admin), $this->userWithRole(Role::Admin)] as $admin) {
            $auth = $this->authorize($admin, 'private-admins.support')->assertOk()->json('auth');

            $this->assertIsString($auth);
            $this->assertStringStartsWith('test-key:', $auth);
        }
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Admin])]
    #[TestWith([Channel::DriverApp, Role::Admin])]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    public function only_an_admin_with_an_admin_panel_token_listens_to_the_channel_of_the_admins(Channel $channel, Role $role): void
    {
        $this->authorize($this->userWithRole($role), 'private-admins.support', $channel)->assertForbidden();
    }

    #[Test]
    public function the_broadcaster_knows_two_channels_and_asks_the_channel_of_the_admins_first(): void
    {
        // `admins.{adminId}` matches the name `admins.support` also, so the sequence is a part of the contract.
        $this->assertSame([SupportRequestBroadcast::Channel, 'admins.{adminId}'], Broadcast::driver()->getChannels()->keys()->all());
        $this->assertSame('admins.support', SupportRequestBroadcast::Channel);
    }

    /**
     * What a client sends to listen to a private channel: the id of its WebSocket connection, and the channel.
     *
     * @return TestResponse<Response>
     */
    private function authorize(User $user, string $channelName, Channel $channel = Channel::AdminPanel): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->postJson('/api/admin/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channelName]);
    }
}
