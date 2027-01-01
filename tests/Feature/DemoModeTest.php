<?php

namespace Tests\Feature;

use App\Mail\ClientWelcome;
use App\Mail\NewClientNotification;
use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Models\PostFeedback;
use App\Models\User;
use App\Notifications\PostActivityNotification;
use App\Services\SocialPublishService;
use App\Support\DemoContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Demo Mode: the public, simulated demo of the client portal at /demo.
 *
 * These tests build the real schema (the migrations contain MySQL-only statements) and RefreshDatabase
 * wipes the database it runs on. Run them only through phpunit.mysql.xml, which points at the separate
 * outsidersmedia_test database (create it once: CREATE DATABASE outsidersmedia_test CHARACTER SET utf8mb4
 * COLLATE utf8mb4_unicode_ci):
 *
 *     vendor/bin/phpunit --configuration phpunit.mysql.xml --filter DemoMode
 *
 * With the plain phpunit.xml (in-memory SQLite) they are skipped, never run against another database.
 */
class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $team;

    protected function setUp(): void
    {
        // Safety net: never wipe a development or live database.
        $connection = $_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: '';
        $database = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: '';

        if ($connection !== 'mysql' || ! str_ends_with((string) $database, '_test')) {
            $this->markTestSkipped('Needs the separate MySQL test database: vendor/bin/phpunit --configuration phpunit.mysql.xml --filter DemoMode');
        }

        parent::setUp();

        $this->withoutVite();
        $this->admin = $this->makeUser('admin');
        $this->team = $this->makeUser('team');
    }

    /** Second safety net, on the connection Laravel actually uses (a DB_URL in .env would beat DB_DATABASE). */
    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mysql' || ! str_ends_with($connection->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Refusing to wipe "' . $connection->getDatabaseName() . '": it is not a dedicated MySQL *_test database.');
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    private function makeUser(string $role): User
    {
        return User::create([
            'name' => ucfirst($role) . ' Tester',
            'email' => $role . '-' . Str::random(6) . '@example.test',
            'password' => 'secret-pass',
            'role' => $role,
            'status' => 'active',
            'timezone' => 'America/New_York',
        ]);
    }

    private function makeClient(array $attributes = []): Client
    {
        return Client::create($attributes + [
            'name' => 'Client ' . Str::random(5),
            'email' => Str::random(8) . '@example.test',
            'timezone' => 'America/New_York',
            'plan_type' => 'starter',
            'status' => 'active',
            'networks' => ['Facebook', 'Instagram'],
        ]);
    }

    private function makeDemoClient(array $attributes = []): Client
    {
        return $this->makeClient($attributes + ['name' => 'Demo Brand', 'is_demo' => true]);
    }

    private function makePost(Client $client, array $attributes = []): Post
    {
        return Post::create($attributes + [
            'client_id' => $client->id,
            'created_by' => $this->team->id,
            'post_type' => 'standard',
            'facebook_message' => 'Caption ' . Str::random(8),
            'instagram_message' => 'Insta ' . Str::random(8),
            'platforms' => ['facebook', 'instagram'],
            'status' => 'pending_client',
            'approval_status' => 'pending',
        ]);
    }

    /** The form fields the admin client screens need, plus overrides. */
    private function clientForm(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Form Client',
            'email' => Str::random(8) . '@example.test',
            'timezone' => 'America/New_York',
            'plan_type' => 'starter',
            'status' => 'active',
        ];
    }

    /** Everything the portal could possibly write, so a test can prove nothing changed. */
    private function databaseFingerprint(): array
    {
        return [
            'clients' => DB::table('clients')->orderBy('id')->get()->toArray(),
            'posts' => DB::table('posts')->orderBy('id')->get()->toArray(),
            'feedback' => DB::table('post_feedback')->orderBy('id')->get()->toArray(),
            'notes' => DB::table('client_notes')->orderBy('id')->get()->toArray(),
            'notifications' => DB::table('notifications')->count(),
        ];
    }

    private function performAction(string $action, Client $client, Post $post)
    {
        $token = $client->share_token;

        return match ($action) {
            'approve' => $this->post(route('client.approve', [$token, $post])),
            'changes' => $this->post(route('client.reject', [$token, $post]), ['feedback' => 'Please make the logo bigger', 'action' => 'request_changes']),
            'reject' => $this->post(route('client.reject', [$token, $post]), ['feedback' => 'Not for us', 'action' => 'reject', 'feedback_name' => 'Jane Prospect']),
            'date' => $this->post(route('client.suggest-date', [$token, $post]), ['suggested_date' => now()->addDays(9)->toDateString(), 'suggested_time' => '14:30']),
            'feedback' => $this->post(route('client.feedback', $token), ['post_id' => $post->id, 'feedback' => 'Love it', 'feedback_name' => 'Sam']),
            'edit' => $this->post(route('client.update-post', [$token, $post]), ['facebook_message' => 'Edited caption by the prospect']),
            'note' => $this->post(route('client.note', $token), ['note' => 'Hello from the demo']),
        };
    }

    public static function portalActions(): array
    {
        return [
            'approve' => ['approve'],
            'request changes' => ['changes'],
            'reject' => ['reject'],
            'suggest a date' => ['date'],
            'feedback' => ['feedback'],
            'suggest edits' => ['edit'],
            'add a note' => ['note'],
        ];
    }

    // ── Setup: who can switch Demo Mode on, and what it does not send ───────────

    public function test_admin_creates_the_demo_client_and_nothing_is_emailed(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->post(route('clients.store'), $this->clientForm(['name' => 'Demo Brand', 'is_demo' => '1']))
            ->assertRedirect();

        $demo = Client::demo()->first();
        $this->assertNotNull($demo);
        $this->assertSame('Demo Brand', $demo->name);
        $this->assertTrue($demo->is_demo);
        Mail::assertNothingSent();
    }

    public function test_a_real_client_is_still_emailed_when_created(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->post(route('clients.store'), $this->clientForm(['is_demo' => '0']))
            ->assertRedirect();

        $this->assertSame(0, Client::demo()->count());
        Mail::assertSent(ClientWelcome::class);
        Mail::assertSent(NewClientNotification::class);
    }

    public function test_only_one_demo_client_can_exist(): void
    {
        $this->makeDemoClient();

        $this->actingAs($this->admin)
            ->post(route('clients.store'), $this->clientForm(['is_demo' => '1']))
            ->assertSessionHasErrors('is_demo');

        $this->assertSame(1, Client::demo()->count());
    }

    public function test_team_members_cannot_switch_demo_mode_on_or_off(): void
    {
        $this->actingAs($this->team)
            ->post(route('clients.store'), $this->clientForm(['is_demo' => '1']))
            ->assertSessionHasErrors('is_demo');
        $this->assertSame(0, Client::demo()->count());

        $demo = $this->makeDemoClient();

        $this->actingAs($this->team)
            ->put(route('clients.update', $demo), $this->clientForm(['email' => $demo->email, 'is_demo' => '0']))
            ->assertSessionHasErrors('is_demo');
        $this->assertTrue($demo->fresh()->is_demo);

        // an ordinary edit by a team member (the field is not even on their form) leaves the flag alone
        $this->actingAs($this->team)
            ->put(route('clients.update', $demo), $this->clientForm(['email' => $demo->email, 'name' => 'Renamed Demo']))
            ->assertSessionHasNoErrors();
        $this->assertTrue($demo->fresh()->is_demo);
        $this->assertSame('Renamed Demo', $demo->fresh()->name);
    }

    public function test_a_client_with_scheduled_or_published_posts_cannot_become_the_demo(): void
    {
        $busy = $this->makeClient();
        $this->makePost($busy, ['status' => 'scheduled', 'scheduled_at' => now()->addDay()]);

        // not even with the confirmation box ticked
        $this->actingAs($this->admin)
            ->put(route('clients.update', $busy), $this->clientForm(['email' => $busy->email, 'is_demo' => '1', 'confirm_public' => '1']))
            ->assertSessionHasErrors('is_demo');
        $this->assertFalse($busy->fresh()->is_demo);
    }

    public function test_switching_on_an_existing_client_needs_an_explicit_confirmation_when_it_has_public_content(): void
    {
        $withPost = $this->makeClient();
        $this->makePost($withPost, ['status' => 'pending_client']);
        $withNote = $this->makeClient();
        ClientNote::create(['client_id' => $withNote->id, 'added_by' => $this->team->id, 'author_name' => 'Team', 'note' => 'Internal thread']);
        $draftsOnly = $this->makeClient();
        $this->makePost($draftsOnly, ['status' => 'draft']);

        // the edit form offers the confirmation box exactly when there is something that would go public
        $this->actingAs($this->admin)->get(route('clients.edit', $withPost))->assertOk()->assertSee('I understand that this client');
        $this->actingAs($this->admin)->get(route('clients.edit', $withNote))->assertOk()->assertSee('I understand that this client');
        $this->actingAs($this->admin)->get(route('clients.edit', $draftsOnly))->assertOk()->assertDontSee('I understand that this client');

        foreach ([$withPost, $withNote] as $client) {
            $this->actingAs($this->admin)
                ->put(route('clients.update', $client), $this->clientForm(['email' => $client->email, 'is_demo' => '1']))
                ->assertSessionHasErrors('is_demo');
            $this->assertFalse($client->fresh()->is_demo);
        }

        // drafts never become public, so a client that only has drafts needs no confirmation
        $this->actingAs($this->admin)
            ->put(route('clients.update', $draftsOnly), $this->clientForm(['email' => $draftsOnly->email, 'is_demo' => '1']))
            ->assertSessionHasNoErrors();
        $this->assertTrue($draftsOnly->fresh()->is_demo);
        $draftsOnly->update(['is_demo' => false]);

        // with the box ticked the switch goes through
        $this->actingAs($this->admin)
            ->put(route('clients.update', $withPost), $this->clientForm(['email' => $withPost->email, 'is_demo' => '1', 'confirm_public' => '1']))
            ->assertSessionHasNoErrors();
        $this->assertTrue($withPost->fresh()->is_demo);
    }

    public function test_switching_demo_mode_on_or_off_retires_the_old_token(): void
    {
        $client = $this->makeClient();
        $post = $this->makePost($client, ['status' => 'pending_client']);
        $original = $client->share_token;

        // on: the token that was mailed to the real client must not stay valid for the public demo
        $this->actingAs($this->admin)
            ->put(route('clients.update', $client), $this->clientForm(['email' => $client->email, 'is_demo' => '1', 'confirm_public' => '1']))
            ->assertSessionHasNoErrors();
        $asDemo = $client->fresh()->share_token;
        $this->assertNotSame($original, $asDemo);
        $this->get(route('client.view', $original))->assertNotFound();
        $this->get(route('client.view', $asDemo))->assertRedirect(route('demo.show'));

        // off: the token printed in every form of the public demo page must stop working, otherwise a stale demo
        // tab (or anyone who saw the page source) could start writing to what is now a real client
        $this->actingAs($this->admin)
            ->put(route('clients.update', $client), $this->clientForm(['email' => $client->email, 'is_demo' => '0']))
            ->assertSessionHasNoErrors();
        $asReal = $client->fresh()->share_token;
        $this->assertNotSame($asDemo, $asReal);

        $before = $this->databaseFingerprint();
        $this->post(route('client.approve', [$asDemo, $post]))->assertNotFound();
        $this->get(route('client.view', $asDemo))->assertNotFound();
        $this->assertEquals($before, $this->databaseFingerprint());
        $this->get(route('client.view', $asReal))->assertOk();
    }

    public function test_an_ordinary_edit_does_not_change_the_clients_token(): void
    {
        $client = $this->makeClient();
        $token = $client->share_token;

        $this->actingAs($this->admin)
            ->put(route('clients.update', $client), $this->clientForm(['email' => $client->email, 'name' => 'Renamed', 'is_demo' => '0']))
            ->assertSessionHasNoErrors();

        $this->assertSame($token, $client->fresh()->share_token);
    }

    public function test_admin_can_switch_demo_mode_off_again(): void
    {
        $demo = $this->makeDemoClient();

        $this->actingAs($this->admin)
            ->put(route('clients.update', $demo), $this->clientForm(['email' => $demo->email, 'is_demo' => '0']))
            ->assertSessionHasNoErrors();

        $this->assertFalse($demo->fresh()->is_demo);
        $this->assertSame(0, Client::demo()->count());
    }

    public function test_team_members_can_still_create_ordinary_clients(): void
    {
        $this->actingAs($this->team)
            ->post(route('clients.store'), $this->clientForm(['name' => 'Ordinary Client']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Client::demo()->count());
        $this->assertSame(1, Client::where('name', 'Ordinary Client')->count());
    }

    public function test_only_admins_see_the_demo_switch_on_the_client_forms(): void
    {
        $client = $this->makeClient();

        $this->actingAs($this->admin)->get(route('clients.create'))->assertOk()->assertSee('Make this the demo client');
        $this->actingAs($this->admin)->get(route('clients.edit', $client))->assertOk()->assertSee('This is the demo client');

        $this->actingAs($this->team)->get(route('clients.create'))->assertOk()->assertDontSee('Make this the demo client');
        $this->actingAs($this->team)->get(route('clients.edit', $client))->assertOk()->assertDontSee('This is the demo client');
    }

    public function test_the_demo_client_shows_a_demo_badge_and_the_demo_link_in_the_admin_screens(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo);

        $this->assertSame(route('demo.show'), $demo->share_url);

        $this->actingAs($this->admin)->get(route('clients.index'))->assertOk()->assertSee('Demo Brand')->assertSee('>Demo<', false);
        $this->actingAs($this->admin)->get(route('clients.show', $demo))->assertOk()->assertSee('Demo client.', false)->assertSee(route('demo.show'));
        $this->actingAs($this->admin)->get(route('posts.index'))->assertOk()->assertSee('Demo Brand');
        $this->actingAs($this->admin)->get(route('posts.show', $post))->assertOk()->assertSee('Demo Brand');
    }

    // ── /demo ───────────────────────────────────────────────────────────────────

    public function test_demo_page_shows_every_post_sent_to_the_client_outside_the_four_week_window_but_no_drafts(): void
    {
        $demo = $this->makeDemoClient();
        $this->makePost($demo, ['facebook_message' => 'Undated sample post', 'scheduled_at' => null]);
        $this->makePost($demo, ['facebook_message' => 'Far future sample post', 'scheduled_at' => now()->addWeeks(10)]);
        $this->makePost($demo, ['facebook_message' => 'Secret draft nobody should see', 'status' => 'draft']);

        $response = $this->get('/demo');

        $response->assertOk()
            ->assertSee('Undated sample post')
            ->assertSee('Far future sample post')
            ->assertDontSee('Secret draft nobody should see')
            ->assertSee('Demo mode.', false)
            ->assertSee('name="robots" content="noindex, nofollow"', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }

    public function test_demo_page_is_offline_without_an_active_demo_client(): void
    {
        $this->get('/demo')->assertNotFound()->assertSee('not available right now');

        $demo = $this->makeDemoClient(['status' => 'inactive']);
        $this->makePost($demo, ['facebook_message' => 'Should stay hidden while offline']);

        $this->get('/demo')->assertNotFound()->assertDontSee('Should stay hidden while offline');

        $demo->update(['status' => 'active']);
        $this->get('/demo')->assertOk()->assertSee('Should stay hidden while offline');
    }

    public function test_the_demo_clients_token_link_forwards_to_the_demo_address(): void
    {
        $demo = $this->makeDemoClient();

        $this->get(route('client.view', $demo->share_token))->assertRedirect(route('demo.show'));
    }

    public function test_a_real_client_portal_is_unchanged_and_has_no_demo_banner(): void
    {
        $client = $this->makeClient();
        $this->makePost($client, ['facebook_message' => 'Inside the window', 'scheduled_at' => now()->addWeek()]);
        $this->makePost($client, ['facebook_message' => 'Beyond the window', 'scheduled_at' => now()->addWeeks(10)]);
        $this->makePost($client, ['facebook_message' => 'Undated, so not shown yet', 'scheduled_at' => null]);

        $this->get(route('client.view', $client->share_token))
            ->assertOk()
            ->assertSee('Inside the window')
            ->assertDontSee('Beyond the window')
            ->assertDontSee('Undated, so not shown yet')
            ->assertDontSee('Demo mode.', false)
            ->assertDontSee('name="robots"', false);
    }

    // ── The six actions: simulated, never saved ─────────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('portalActions')]
    public function test_a_demo_action_changes_nothing_in_the_database_and_notifies_nobody(string $action): void
    {
        Mail::fake();
        Notification::fake();

        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo);
        $before = $this->databaseFingerprint();

        $this->performAction($action, $demo, $post)->assertRedirect(route('demo.show'));

        $this->assertEquals($before, $this->databaseFingerprint());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_approving_shows_on_the_page_after_the_redirect_and_is_gone_on_refresh(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo);

        $this->post(route('client.approve', [$demo->share_token, $post]))->assertRedirect(route('demo.show'));

        $this->get('/demo')->assertOk()
            ->assertSee('Approved by Demo Brand')
            ->assertSee('Post approved!')
            ->assertDontSee('Pending Review');

        // a refresh is a page load without the marker: back to the original content
        $this->get('/demo')->assertOk()
            ->assertSee('Pending Review')
            ->assertDontSee('Approved by Demo Brand');

        $this->assertSame('pending_client', $post->fresh()->status);
    }

    public function test_several_actions_add_up_until_the_next_refresh(): void
    {
        $demo = $this->makeDemoClient();
        $first = $this->makePost($demo, ['facebook_message' => 'First sample post']);
        $second = $this->makePost($demo, ['facebook_message' => 'Second sample post']);

        $this->performAction('approve', $demo, $first);
        $this->get('/demo')->assertSee('Approved by Demo Brand');

        $this->performAction('changes', $demo, $second);
        $this->get('/demo')->assertOk()
            ->assertSee('Approved by Demo Brand')
            ->assertSee('Changes Requested')
            ->assertSee('Please make the logo bigger');

        $this->get('/demo')->assertOk()
            ->assertDontSee('Approved by Demo Brand')
            ->assertDontSee('Changes Requested')
            ->assertDontSee('Please make the logo bigger');
    }

    public function test_a_failed_validation_does_not_wipe_the_earlier_clicks(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo);

        $this->performAction('approve', $demo, $post);
        $this->get('/demo')->assertSee('Approved by Demo Brand');

        $this->from('/demo')
            ->post(route('client.feedback', $demo->share_token), ['post_id' => $post->id, 'feedback' => ''])
            ->assertRedirect('/demo')
            ->assertSessionHasErrors('feedback');

        $this->get('/demo')->assertOk()->assertSee('Approved by Demo Brand');
    }

    public function test_demo_actions_follow_the_same_rules_as_the_real_portal(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo);
        $token = $demo->share_token;

        $this->post(route('client.suggest-date', [$token, $post]), ['suggested_date' => now()->subDays(3)->toDateString()])
            ->assertSessionHasErrors('suggested_date');
        $this->post(route('client.reject', [$token, $post]), ['feedback' => '', 'action' => 'request_changes'])
            ->assertSessionHasErrors('feedback');
        $this->post(route('client.reject', [$token, $post]), ['feedback' => 'Hmm', 'action' => 'explode'])
            ->assertSessionHasErrors('action');
        $this->post(route('client.note', $token), ['note' => ''])->assertSessionHasErrors('note');

        // a post can be approved only once, and only while it awaits the client
        $this->post(route('client.approve', [$token, $post]))->assertSessionHas('success');
        $this->post(route('client.approve', [$token, $post]))
            ->assertSessionHas('error', 'Only posts awaiting your review can be approved.');
        $this->post(route('client.reject', [$token, $post]), ['feedback' => 'Too late', 'action' => 'request_changes'])
            ->assertSessionHas('error', 'Only posts awaiting your review can have changes requested.');

        // another client's post is off limits
        $other = $this->makePost($this->makeClient());
        $this->post(route('client.approve', [$token, $other]))->assertForbidden();
    }

    public function test_a_suggested_date_appears_on_the_card(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo, ['scheduled_at' => null]);
        $wanted = now()->addDays(10)->setTime(14, 30);

        $this->post(route('client.suggest-date', [$demo->share_token, $post]), [
            'suggested_date' => $wanted->toDateString(),
            'suggested_time' => '14:30',
        ])->assertRedirect(route('demo.show'));

        $this->get('/demo')->assertOk()
            ->assertSee($wanted->format('M d, Y g:i A'))
            ->assertSee('Suggested publish date');

        $this->assertNull($post->fresh()->scheduled_at);
    }

    public function test_suggested_edits_and_notes_live_only_for_the_visit(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo, ['facebook_message' => 'Original caption']);
        $token = $demo->share_token;

        $this->post(route('client.update-post', [$token, $post]), ['facebook_message' => 'Prospect rewrote this']);
        $this->post(route('client.note', $token), ['note' => 'Please call me']);

        $this->get('/demo')->assertOk()
            ->assertSee('Prospect rewrote this')
            ->assertDontSee('Original caption')
            ->assertSee('Please call me');

        // a note written during the visit can be edited during the visit (it has no database row)
        $this->put(route('client.note.update', [$token, -1]), ['note' => 'Please email me'])->assertRedirect(route('demo.show'));
        $this->get('/demo')->assertOk()->assertSee('Please email me')->assertDontSee('Please call me');

        $this->put(route('client.note.update', [$token, -9]), ['note' => 'Nope'])->assertNotFound();

        // the 404 above still left its marker for one page load; the load after that is the refresh
        $this->get('/demo')->assertOk();
        $this->get('/demo')->assertOk()
            ->assertSee('Original caption')
            ->assertDontSee('Prospect rewrote this')
            ->assertDontSee('Please email me');

        $this->assertSame(0, ClientNote::count());
        $this->assertSame('Original caption', $post->fresh()->facebook_message);
    }

    public function test_stored_notes_can_be_edited_for_the_visit_only_when_they_are_the_clients_own(): void
    {
        $demo = $this->makeDemoClient();
        $this->makePost($demo);
        $clientNote = ClientNote::create(['client_id' => $demo->id, 'added_by' => null, 'author_name' => 'Demo Brand', 'note' => 'Stored client note']);
        $teamNote = ClientNote::create(['client_id' => $demo->id, 'added_by' => $this->team->id, 'author_name' => 'Team', 'note' => 'Stored team note']);
        $before = $this->databaseFingerprint();

        $this->put(route('client.note.update', [$demo->share_token, $teamNote->id]), ['note' => 'Hacked'])->assertForbidden();

        $this->put(route('client.note.update', [$demo->share_token, $clientNote->id]), ['note' => 'Edited for this visit'])
            ->assertRedirect(route('demo.show'));
        $this->get('/demo')->assertOk()->assertSee('Edited for this visit')->assertDontSee('Stored client note');

        $this->assertEquals($before, $this->databaseFingerprint());
    }

    public function test_demo_actions_are_rate_limited(): void
    {
        $demo = $this->makeDemoClient();

        for ($i = 0; $i < 200; $i++) {
            $this->post(route('client.note', $demo->share_token), ['note' => 'spam ' . $i])->assertRedirect();
        }

        $this->post(route('client.note', $demo->share_token), ['note' => 'one too many'])->assertStatus(429);
    }

    public function test_demo_page_loads_are_rate_limited_per_visitor_and_not_for_everybody(): void
    {
        // The limit sits in front of the controller, so an offline demo (no demo client) is enough to count hits.
        for ($i = 0; $i < 300; $i++) {
            $this->assertNotSame(429, $this->withHeader('User-Agent', 'visitor-one')->get('/demo')->getStatusCode());
        }

        $this->withHeader('User-Agent', 'visitor-one')->get('/demo')->assertStatus(429)->assertHeader('Retry-After');

        // another visitor (same address, other browser) is not affected
        $this->assertNotSame(429, $this->withHeader('User-Agent', 'visitor-two')->get('/demo')->getStatusCode());
    }

    public function test_an_expired_demo_page_starts_the_demo_over_instead_of_showing_page_expired(): void
    {
        $demo = $this->makeDemoClient();
        $demoPost = $this->makePost($demo);
        $real = $this->makeClient();
        $realPost = $this->makePost($real);

        // CSRF checking is skipped while unit testing; switch it on, then post without a valid token
        $this->app['env'] = 'production';

        $this->post(route('client.approve', [$demo->share_token, $demoPost]))
            ->assertRedirect(route('demo.show'))
            ->assertSessionHas('success', 'The demo was restarted. Go ahead and try it again.');

        // a real client keeps the normal "Page Expired" screen
        $this->post(route('client.approve', [$real->share_token, $realPost]))->assertStatus(419);
    }

    // ── A real client is untouched ──────────────────────────────────────────────

    public function test_a_real_clients_portal_actions_still_save_and_notify(): void
    {
        Notification::fake();

        $client = $this->makeClient();
        $post = $this->makePost($client, ['scheduled_at' => now()->addDays(3)]);
        $token = $client->share_token;

        $this->post(route('client.approve', [$token, $post]))->assertSessionHas('success');
        $this->assertSame('pending_approval', $post->fresh()->status);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'action' => 'approve']);
        Notification::assertSentTo($this->admin, PostActivityNotification::class);

        $changes = $this->makePost($client, ['scheduled_at' => now()->addDays(3)]);
        $this->post(route('client.reject', [$token, $changes]), ['feedback' => 'Darker please', 'action' => 'request_changes'])->assertSessionHas('success');
        $this->assertSame('changes_requested', $changes->fresh()->status);
        Notification::assertSentTo($this->team, PostActivityNotification::class);

        $when = now()->addDays(12)->setTime(9, 0);
        $this->post(route('client.suggest-date', [$token, $changes]), ['suggested_date' => $when->toDateString(), 'suggested_time' => '09:00']);
        $this->assertTrue($changes->fresh()->scheduled_at->equalTo($when));
        $this->assertDatabaseHas('post_feedback', ['post_id' => $changes->id, 'action' => 'suggest_date']);

        $this->post(route('client.feedback', $token), ['post_id' => $changes->id, 'feedback' => 'Thanks']);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $changes->id, 'feedback' => 'Thanks']);

        $this->post(route('client.update-post', [$token, $changes]), ['facebook_message' => 'A new caption']);
        $this->assertSame('A new caption', $changes->fresh()->facebook_message);

        $this->post(route('client.note', $token), ['note' => 'A real note']);
        $note = ClientNote::where('note', 'A real note')->firstOrFail();
        $this->put(route('client.note.update', [$token, $note->id]), ['note' => 'A real note, edited'])->assertSessionHas('success');
        $this->assertSame('A real note, edited', $note->fresh()->note);

        // one client's note id can not be edited through another client's link
        $stranger = $this->makeClient();
        $this->put(route('client.note.update', [$stranger->share_token, $note->id]), ['note' => 'x'])->assertForbidden();

        // an id that does not exist (the negative ids only exist in a demo visitor's session) is a plain 404
        $this->put(route('client.note.update', [$token, -1]), ['note' => 'x'])->assertNotFound();
        $this->put(route('client.note.update', [$token, 999999]), ['note' => 'x'])->assertNotFound();
    }

    // ── Guards ──────────────────────────────────────────────────────────────────

    public function test_staff_cannot_approve_schedule_or_return_a_demo_post(): void
    {
        $demo = $this->makeDemoClient();
        $message = "Demo posts can't be approved, scheduled or published.";

        $pending = $this->makePost($demo, ['status' => 'pending_approval']);
        $this->actingAs($this->admin)->post(route('posts.approve', $pending))->assertSessionHas('error', $message);
        $this->actingAs($this->admin)->post(route('posts.return-to-client', $pending))->assertSessionHas('error', $message);
        $this->assertSame('pending_approval', $pending->fresh()->status);

        $approved = $this->makePost($demo, ['status' => 'approved']);
        $this->actingAs($this->admin)
            ->post(route('posts.schedule', $approved), ['scheduled_at' => now()->addDay()->toDateTimeString()])
            ->assertSessionHas('error', $message);
        $this->assertSame('approved', $approved->fresh()->status);
    }

    public function test_a_refusal_is_visible_on_the_post_page(): void
    {
        // The post page used to print success messages only, so a refused click looked like nothing happened.
        $pending = $this->makePost($this->makeDemoClient(), ['status' => 'pending_approval']);

        $this->actingAs($this->admin)
            ->from(route('posts.show', $pending))
            ->followingRedirects()
            ->post(route('posts.approve', $pending))
            ->assertOk()
            ->assertSee("Demo posts can't be approved, scheduled or published.");

        // and the same banner now also shows the older, ordinary refusals
        $wrongState = $this->makePost($this->makeClient(), ['status' => 'approved']);

        $this->actingAs($this->admin)
            ->from(route('posts.show', $wrongState))
            ->followingRedirects()
            ->post(route('posts.approve', $wrongState))
            ->assertOk()
            ->assertSee('Only posts pending approval can be approved.');
    }

    public function test_staff_can_still_send_a_demo_post_to_the_client_and_real_posts_are_unaffected(): void
    {
        $demo = $this->makeDemoClient();
        $draft = $this->makePost($demo, ['status' => 'draft']);

        $this->actingAs($this->team)->post(route('posts.submit-approval', $draft))->assertSessionHas('success');
        $this->assertSame('pending_client', $draft->fresh()->status);

        $real = $this->makePost($this->makeClient(), ['status' => 'pending_approval']);
        $this->actingAs($this->admin)->post(route('posts.approve', $real))->assertSessionHas('success');
        $this->assertSame('approved', $real->fresh()->status);
    }

    public function test_the_scheduler_never_offers_a_demo_post_to_the_publish_service(): void
    {
        $demoPost = $this->makePost($this->makeDemoClient(), ['status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);
        $realPost = $this->makePost($this->makeClient(), ['status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);

        // the service refuses demo posts too, so watch what the scheduler's own query hands to it
        $spy = new class extends SocialPublishService {
            public array $offered = [];

            public function publish(Post $post): bool
            {
                $this->offered[] = $post->id;

                return parent::publish($post);
            }
        };
        $this->app->instance(SocialPublishService::class, $spy);

        Artisan::call('posts:publish-scheduled');

        $this->assertSame([$realPost->id], $spy->offered);
        $this->assertSame('published', $realPost->fresh()->status);
        $this->assertSame('scheduled', $demoPost->fresh()->status);
    }

    public function test_the_publish_service_refuses_a_demo_post_even_when_asked_directly(): void
    {
        $demo = $this->makeDemoClient();
        $post = $this->makePost($demo, ['status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);

        $this->assertFalse(app(SocialPublishService::class)->publish($post));
        $this->assertSame('scheduled', $post->fresh()->status);

        // also once the demo client has been deleted (its posts still exist)
        $demo->delete();
        $this->assertFalse(app(SocialPublishService::class)->publish(Post::find($post->id)));
        $this->assertSame('scheduled', $post->fresh()->status);
    }

    // ── Statistics ──────────────────────────────────────────────────────────────

    private function statisticsSnapshot(): array
    {
        $dashboard = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();
        $analytics = $this->actingAs($this->admin)->get(route('admin.analytics.index'))->assertOk();
        $team = $this->actingAs($this->team)->get(route('team.dashboard'))->assertOk();
        $events = $this->actingAs($this->admin)->getJson(route('calendar.events'))->assertOk();
        $feedback = $this->actingAs($this->admin)->get(route('feedback.index', ['type' => 'all']))->assertOk();
        $posts = $this->actingAs($this->admin)->get(route('posts.index'))->assertOk();

        $viewData = fn ($response, array $keys) => $this->plain(collect($keys)->mapWithKeys(fn ($key) => [$key => $response->viewData($key)]));

        return [
            'admin dashboard' => $viewData($dashboard, [
                'stats', 'recentFeedback', 'upcomingPosts', 'recentNotes', 'teamActivity', 'weeklyPostsData', 'postsPerClient',
                'totalRevisions', 'postsWithChangesRequested', 'monthlyPosts',
            ]),
            'analytics' => $viewData($analytics, [
                'totalPosts', 'totalClients', 'publishedThisMonth', 'createdThisMonth', 'totalRevisions', 'postsNeedingChanges',
                'pendingApproval', 'scheduledCount', 'postsPerClient', 'feedbackByAction', 'clientFeedbackCount', 'teamFeedbackCount',
                'feedbackByMonth', 'postsByStatus', 'postsByCreator', 'platformUsage', 'postsByType', 'funnel', 'recentFeedback',
            ]),
            'team dashboard' => $viewData($team, [
                'stats', 'postsNeedingAction', 'recentClientFeedback', 'upcomingPosts', 'recentPosts', 'calendarPosts',
            ]),
            'calendar events' => $events->json(),
            'feedback inbox' => [$feedback->viewData('feedback')->total(), $this->plain($feedback->viewData('feedback')->items())],
            // the counters in the sidebar (they are added to the layout, not to the page's own view data)
            'admin sidebar' => $this->sidebarBadge($posts->getContent(), 'bg-yellow-500'),
            'team sidebar' => [
                $this->sidebarBadge($team->getContent(), 'bg-yellow-500'),
                $this->sidebarBadge($team->getContent(), 'bg-orange-500'),
            ],
        ];
    }

    /** Anything a screen received, flattened to plain arrays so two snapshots can be compared. */
    private function plain(mixed $value): mixed
    {
        return json_decode(json_encode($value), true);
    }

    /** The number inside the first sidebar badge that has the given colour class (0 when there is none). */
    private function sidebarBadge(string $html, string $colourClass): int
    {
        return preg_match('/' . preg_quote($colourClass, '/') . '[^>]*>\s*(\d+)\s*</', $html, $match) ? (int) $match[1] : 0;
    }

    public function test_statistics_screens_do_not_count_the_demo_client(): void
    {
        $real = $this->makeClient();
        $realPost = $this->makePost($real, ['status' => 'pending_approval', 'scheduled_at' => now()->addDay()]);
        PostFeedback::create(['post_id' => $realPost->id, 'client_name' => $real->name, 'feedback' => 'Real feedback', 'is_client_feedback' => true]);

        $before = $this->statisticsSnapshot();
        $this->assertSame(1, $before['admin sidebar'], 'the sidebar should show the one real post waiting for approval');

        // a busy demo: clients, posts in every status, feedback, notes, scheduled dates
        $demo = $this->makeDemoClient();
        $statusFields = [
            'draft' => [],
            'pending_client' => [],
            'pending_approval' => ['approval_status' => 'approved'],
            'changes_requested' => ['approval_status' => 'changes_requested'],
            'approved' => ['approval_status' => 'approved', 'approved_by' => $this->admin->id, 'approved_at' => now()],
            'scheduled' => ['approval_status' => 'approved', 'approved_at' => now()],
            'published' => ['approval_status' => 'approved', 'approved_at' => now(), 'published_at' => now()],
        ];
        foreach ($statusFields as $status => $fields) {
            $post = $this->makePost($demo, $fields + ['status' => $status, 'scheduled_at' => now()->addDays(2), 'facebook_message' => "Demo {$status} post"]);
            PostFeedback::create(['post_id' => $post->id, 'client_name' => $demo->name, 'feedback' => "Demo feedback {$status}", 'is_client_feedback' => true]);
        }
        ClientNote::create(['client_id' => $demo->id, 'added_by' => null, 'author_name' => $demo->name, 'note' => 'Demo note']);

        // the demo data really is there...
        $this->assertSame(8, Post::count());
        $this->assertSame(2, Client::count());
        $this->assertSame(8, PostFeedback::count());

        // ...and none of it moves a single number
        $this->assertSame($before, $this->statisticsSnapshot());

        // while the team's own screens still show it
        $this->actingAs($this->admin)->get(route('clients.index'))->assertSee('Demo Brand');
        $this->actingAs($this->admin)->get(route('posts.index'))->assertSee('Demo Brand');
        $this->actingAs($this->admin)->get(route('client-notes.index'))->assertOk();
    }

    public function test_the_hide_flag_never_leaks_into_other_requests(): void
    {
        $demo = $this->makeDemoClient();
        $this->makePost($demo);

        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();

        $this->assertFalse(app(DemoContext::class)->isHiding());
        $this->assertSame(1, Post::count());
        $this->assertSame(1, Client::count());
    }

    public function test_the_real_scope_leaves_out_the_demo_clients_rows(): void
    {
        $demo = $this->makeDemoClient();
        $real = $this->makeClient();
        $demoPost = $this->makePost($demo);
        $realPost = $this->makePost($real);
        $demoFeedback = PostFeedback::create(['post_id' => $demoPost->id, 'feedback' => 'd', 'is_client_feedback' => true]);
        $realFeedback = PostFeedback::create(['post_id' => $realPost->id, 'feedback' => 'r', 'is_client_feedback' => true]);
        $demoNote = ClientNote::create(['client_id' => $demo->id, 'author_name' => 'x', 'note' => 'd']);
        $realNote = ClientNote::create(['client_id' => $real->id, 'author_name' => 'x', 'note' => 'r']);

        $this->assertSame([$real->id], Client::real()->pluck('id')->all());
        $this->assertSame([$realPost->id], Post::real()->pluck('id')->all());
        $this->assertSame([$realFeedback->id], PostFeedback::real()->pluck('id')->all());
        $this->assertSame([$realNote->id], ClientNote::real()->pluck('id')->all());

        // soft-deleted demo clients keep their posts out of the numbers too (the cached list follows the change by itself)
        $demo->delete();
        $this->assertSame([$realPost->id], Post::real()->pluck('id')->all());
        $this->assertTrue(Post::find($demoPost->id)->isDemo());
        $this->assertFalse(Post::find($realPost->id)->isDemo());
    }

    public function test_search_engines_are_told_to_stay_away(): void
    {
        $this->assertStringContainsString('Disallow: /demo', file_get_contents(public_path('robots.txt')));
    }
}
