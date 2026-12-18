<?php

namespace Tests\Feature;

use App\Jobs\ExecuteActionListJob;
use App\Jobs\RunDatabaseBackupJob;
use App\Jobs\RunDatabaseTransportJob;
use App\Jobs\SendMailJob;
use App\Models\ActionList;
use App\Models\ActionListAction;
use App\Models\Archive;
use App\Models\ArchiveReservation;
use App\Models\ArchiveWaitlistEntry;
use App\Models\DataPortabilityOperation;
use App\Models\DataPortabilityTransportProfile;
use App\Models\EmailTemplate;
use App\Models\Event;
use App\Models\MailAccount;
use App\Models\MailGroupAccount;
use App\Models\MailTransportGroup;
use App\Models\Reservation;
use App\Models\Setting;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Models\WebhookTemplate;
use App\Services\ActionListService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ActionListExecutionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create an action list with the given actions.
     *
     * @param array $actions Each entry: [type, config, enabled?, sortOrder?]
     */
    private function makeList(bool $active = true, array $actions = [], bool $moderationSelectable = true): ActionList
    {
        $list = ActionList::create([
            'name' => 'Test Action List '.$this->uniqueSuffix(),
            'active' => $active,
            'moderation_selectable' => $moderationSelectable,
        ]);

        foreach ($actions as $i => $action) {
            $this->addAction($list, $action[0], $action[1], $action[2] ?? true, $action[3] ?? $i);
        }

        return $list;
    }

    private function addAction(ActionList $list, string $type, array $config, bool $enabled = true, int $sortOrder = 0): ActionListAction
    {
        return ActionListAction::create([
            'action_list_id' => $list->id,
            'type' => $type,
            'config' => $config,
            'enabled' => $enabled,
            'sort_order' => $sortOrder,
        ]);
    }

    private function uniqueSuffix(): string
    {
        static $counter = 0;

        return 'exec-'.(++$counter).'-'.uniqid();
    }

    /** Read a setting value back through the model (decrypts encrypted values). */
    private function settingValue(string $key): ?string
    {
        $setting = Setting::where('name', $key)->first();

        return $setting?->value;
    }

    private function execute(int $actionListId, array $context = [], ?array $actionIds = null): void
    {
        app(ActionListService::class)->executeActionList($actionListId, $context, $actionIds);
    }

    public function test_inactive_action_list_is_skipped(): void
    {
        $key = 'test_setting_inactive_list_1';
        $list = $this->makeList(false, [
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'should-not-run']],
        ]);

        $this->execute($list->id);

        $this->assertDatabaseMissing('settings', ['name' => $key]);
        $this->assertNull($this->settingValue($key));
    }

    public function test_disabled_action_is_skipped_while_enabled_sibling_runs(): void
    {
        $disabledKey = 'test_setting_disabled_sibling_1';
        $enabledKey = 'test_setting_disabled_sibling_2';
        $list = $this->makeList(true, [
            ['change_setting', ['setting_key' => $disabledKey, 'setting_value' => 'off'], false, 0],
            ['change_setting', ['setting_key' => $enabledKey, 'setting_value' => 'on'], true, 1],
        ]);

        $this->execute($list->id);

        $this->assertNull($this->settingValue($disabledKey));
        $this->assertSame('on', $this->settingValue($enabledKey));
    }

    public function test_unknown_action_type_is_logged_and_list_continues(): void
    {
        \Log::spy();
        $key = 'test_setting_unknown_type_1';
        $list = $this->makeList(true, [
            ['totally_bogus', ['whatever' => 'yes'], true, 0],
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'continued'], true, 1],
        ]);

        $this->execute($list->id);

        // The unknown type throws inside executeAction(); the per-action try/catch
        // logs it and the list continues with the next action.
        $this->assertSame('continued', $this->settingValue($key));
        \Log::shouldHaveReceived('error');
    }

    public function test_selected_action_ids_filter_limits_execution(): void
    {
        $keyA = 'test_setting_filter_a';
        $keyB = 'test_setting_filter_b';
        $keyC = 'test_setting_filter_c';

        $list = $this->makeList(true, []);
        $actionA = $this->addAction($list, 'change_setting', ['setting_key' => $keyA, 'setting_value' => 'a'], true, 0);
        $actionB = $this->addAction($list, 'change_setting', ['setting_key' => $keyB, 'setting_value' => 'b'], true, 1);
        $this->addAction($list, 'change_setting', ['setting_key' => $keyC, 'setting_value' => 'c'], true, 2);

        $this->execute($list->id, [], [$actionB->id]);

        $this->assertSame('b', $this->settingValue($keyB));
        $this->assertNull($this->settingValue($keyA));
        $this->assertNull($this->settingValue($keyC));
    }

    public function test_change_setting_action_creates_and_updates_setting(): void
    {
        $key = 'test_setting_create_and_update_1';

        // Pre-existing setting with an old value.
        $setting = Setting::firstOrNew(['name' => $key]);
        $setting->value = 'old';
        $setting->save();

        $list = $this->makeList(true, [
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'new']],
        ]);

        $this->execute($list->id);

        $this->assertDatabaseHas('settings', ['name' => $key]);
        $this->assertSame('new', $this->settingValue($key));
        $this->assertSame('new', app(SettingsService::class)->get($key));
    }

    public function test_change_default_guest_token_action_sets_fixed_token(): void
    {
        // Exactly one active guest user, so resolveDefaultGuestUser() is deterministic.
        $guest = User::factory()->guest()->create(['api_token' => 'oldtoken123']);

        $list = $this->makeList(true, [
            ['change_default_guest_token', [
                'use_random_token' => false,
                'token_value' => 'guesttoken123',
            ]],
        ]);

        $this->execute($list->id);

        $guest->refresh();
        $this->assertSame('guesttoken123', $guest->api_token);
        $this->assertFalse((bool) $guest->api_token_is_hashed);
    }

    public function test_change_default_guest_token_random_variant_produces_lowercase_alnum(): void
    {
        $guest = User::factory()->guest()->create();

        $list = $this->makeList(true, [
            ['change_default_guest_token', [
                'use_random_token' => true,
                'random_length' => 8,
            ]],
        ]);

        $this->execute($list->id);

        $token = $guest->refresh()->api_token;
        $this->assertMatchesRegularExpression('/^[a-z0-9]{8}$/', (string) $token);
    }

    public function test_webhook_action_posts_template_payload_with_context_and_resolved_placeholders(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        // Deterministic title: {{event_title}} is resolved from the DB via
        // EventService::next() (active events with start_at >= now-1day), and the
        // replacement is strtr'd into the JSON payload — a title with quotes or
        // backslashes would corrupt the JSON, so keep it plain.
        $event = Event::factory()->create(['title' => 'Test Event Alpha']);

        $template = WebhookTemplate::factory()->create([
            'url' => 'https://hook.example.test/incoming',
            'payload_template' => '{"event_title":"{{event_title}}","ping":"pong"}',
        ]);

        $list = $this->makeList(true, [
            ['webhook', ['webhook_template_id' => $template->id]],
        ]);

        $this->execute($list->id, ['event' => $event]);

        Http::assertSent(function ($request) use ($event) {
            return $request->url() === 'https://hook.example.test/incoming'
                && ($request['event_title'] ?? null) === 'Test Event Alpha'
                && ($request['ping'] ?? null) === 'pong'
                && ($request['event']['id'] ?? null) === $event->id
                && ($request['event']['title'] ?? null) === 'Test Event Alpha';
        });
    }

    public function test_webhook_action_payload_override_replaces_template_payload(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        $event = Event::factory()->create(['title' => 'Override Event']);
        $template = WebhookTemplate::factory()->create([
            'url' => 'https://hook.example.test/override',
            'payload_template' => '{"ping":"pong"}',
        ]);

        $list = $this->makeList(true, [
            ['webhook', [
                'webhook_template_id' => $template->id,
                'payload_override' => ['custom' => 'yes'],
            ]],
        ]);

        $this->execute($list->id, ['event' => $event]);

        Http::assertSent(function ($request) use ($event) {
            return ($request['custom'] ?? null) === 'yes'
                && !array_key_exists('ping', $request->data())
                // context merge still applies to the override payload
                && ($request['event']['id'] ?? null) === $event->id;
        });
    }

    public function test_webhook_action_with_missing_template_fails_but_list_continues(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        $key = 'test_setting_webhook_continues_1';

        $list = $this->makeList(true, [
            // Sort 0: webhook with a nonexistent template — throws RuntimeException,
            // swallowed by the per-action try/catch.
            ['webhook', ['webhook_template_id' => 999999], true, 0],
            // Sort 1: must still run.
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'continued'], true, 1],
        ]);

        $this->execute($list->id);

        $this->assertSame('continued', $this->settingValue($key));
        Http::assertNothingSent();
    }

    /**
     * Email transport setup: group + account (rate limiting off, no Redis needed)
     * + template bound to the group.
     *
     * @return array{group: MailTransportGroup, account: MailAccount, template: EmailTemplate}
     */
    private function mailTransportSetup(): array
    {
        $group = MailTransportGroup::factory()->create();
        $account = MailAccount::factory()->create();
        MailGroupAccount::factory()->assign($group, $account)->create();

        $template = EmailTemplate::factory()->withTransportGroup($group)->create([
            'subject' => 'Hello {{name}}',
            'body' => 'Body for {{email}}',
        ]);

        return compact('group', 'account', 'template');
    }

    /**
     * Read a private readonly property off a queued job instance.
     *
     * Ruling: email assertions use Queue::fake + SendMailJob property assertions
     * instead of Mail::fake — SendMailJob sends raw closure mail
     * (Mail::mailer($name)->send([], [], fn)) and Laravel's MailFake only records
     * Mailable instances, so Mail::fake would silently record nothing here.
     */
    private function jobProperty(SendMailJob $job, string $property): mixed
    {
        return (new \ReflectionProperty($job, $property))->getValue($job);
    }

    /**
     * Collect pushed SendMailJob instances from the queue fake.
     *
     * QueueFake::push records jobs grouped by class:
     * ['App\Jobs\SendMailJob' => [['job' => ..., 'queue' => ..., 'data' => ...], ...]]
     * so pushedJobs() must be flattened before instanceof filtering.
     *
     * @return SendMailJob[]
     */
    private function pushedMailJobs(): array
    {
        $jobs = [];
        foreach (Queue::pushedJobs() as $entries) {
            foreach ($entries as $entry) {
                if (($entry['job'] ?? null) instanceof SendMailJob) {
                    $jobs[] = $entry['job'];
                }
            }
        }

        return $jobs;
    }

    public function test_email_action_dispatches_one_job_per_unique_recipient_with_rendered_content(): void
    {
        Queue::fake();
        ['group' => $group, 'account' => $account, 'template' => $template] = $this->mailTransportSetup();

        // Custom recipients carry a duplicate on purpose: deduplicate=true must
        // collapse the repeated plaintext address (dedup works for plaintext).
        User::factory()->withRole('admin')->create([
            'name' => 'Admin Name',
            'email' => 'admin@internal.test',
        ]);
        // Moderator role exercises the 'moderators' branch of roleMap.
        User::factory()->withRole('moderator')->create([
            'name' => 'Mod Name',
            'email' => 'mod@internal.test',
        ]);

        $list = $this->makeList(true, [
            ['email', [
                'template_id' => $template->id,
                'recipients' => [
                    'attendees' => false,
                    'waitlist' => false,
                    'admins' => true,
                    'moderators' => true,
                    'custom' => 'alice@custom.test,bob@custom.test,alice@custom.test,not-an-email',
                ],
            ]],
        ]);

        $this->execute($list->id);

        $jobs = $this->pushedMailJobs();

        // 2 unique customs (duplicate + invalid filtered) + 1 admin + 1 moderator = 4
        $this->assertCount(4, $jobs);

        $emails = array_map(fn (SendMailJob $job) => $this->jobProperty($job, 'toEmail'), $jobs);
        $this->assertEqualsCanonicalizing(
            ['alice@custom.test', 'bob@custom.test', 'admin@internal.test', 'mod@internal.test'],
            $emails
        );

        foreach ($jobs as $job) {
            $this->assertSame($group->id, $this->jobProperty($job, 'transportGroupId'));
            $this->assertSame($account->id, $this->jobProperty($job, 'transportAccountId'));
        }

        // Rendered subject for the admin recipient ({{name}} token, plaintext path).
        $adminJob = collect($jobs)->first(fn (SendMailJob $job) => $this->jobProperty($job, 'toEmail') === 'admin@internal.test');
        $this->assertNotNull($adminJob);
        $this->assertSame('Hello Admin Name', $this->jobProperty($adminJob, 'subject'));
    }

    /**
     * Characterization (behavior discovery, 2026-12-18): collectRecipients()
     * selects reservation/waitlist rows WITHOUT the email_encrypted flag column,
     * so the model's decrypting accessor returns raw ciphertext. SendMailJob
     * decrypts toEmail at send time (delivery still works), but:
     *  - deduplicate=true cannot collapse a reservation + waitlist pair sharing
     *    one address (distinct IVs => distinct ciphertexts => unique('email') misses),
     *  - {{email}} placeholders in subject/body carry ciphertext.
     * This test pins that current behavior; a fix belongs to a follow-up issue.
     */
    public function test_email_action_attendee_and_waitlist_emails_stay_encrypted_and_skip_deduplication(): void
    {
        Queue::fake();
        ['group' => $group, 'account' => $account, 'template' => $template] = $this->mailTransportSetup();

        Reservation::factory()->create(['display_name' => 'Alice R', 'email' => 'alice@r.test']);
        // Same address as the reservation — current behavior does NOT dedupe this pair.
        WaitlistEntry::factory()->create(['display_name' => 'Alice W', 'email' => 'alice@r.test']);

        $list = $this->makeList(true, [
            ['email', [
                'template_id' => $template->id,
                'recipients' => ['attendees' => true, 'waitlist' => true],
            ]],
        ]);

        $this->execute($list->id);

        $jobs = $this->pushedMailJobs();
        $this->assertCount(2, $jobs);

        $toEmails = array_map(fn (SendMailJob $job) => $this->jobProperty($job, 'toEmail'), $jobs);
        foreach ($toEmails as $toEmail) {
            $this->assertStringStartsWith('eyJ', (string) $toEmail, 'recipient email should still be ciphertext at dispatch time');
            $this->assertSame('alice@r.test', Crypt::decryptString((string) $toEmail));
        }
        // Distinct IVs => distinct ciphertexts => the reason deduplication misses.
        $this->assertNotSame($toEmails[0], $toEmails[1]);

        // {{name}} still renders; {{email}} in the body carries ciphertext.
        $aliceJob = collect($jobs)->first(fn (SendMailJob $job) => $this->jobProperty($job, 'subject') === 'Hello Alice R');
        $this->assertNotNull($aliceJob);
        $this->assertStringStartsWith('Body for eyJ', (string) $this->jobProperty($aliceJob, 'body'));

        foreach ($jobs as $job) {
            $this->assertSame($group->id, $this->jobProperty($job, 'transportGroupId'));
            $this->assertSame($account->id, $this->jobProperty($job, 'transportAccountId'));
        }
    }

    public function test_email_action_skips_every_recipient_when_template_has_no_transport_group(): void
    {
        Queue::fake();

        // Template without a transport group: queueBroadcast resolves no effective
        // group and skips every recipient (guard pinned by this test).
        $template = EmailTemplate::factory()->create();
        Reservation::factory()->create(['display_name' => 'Alice R', 'email' => 'alice@r.test']);

        $list = $this->makeList(true, [
            ['email', [
                'template_id' => $template->id,
                'recipients' => ['attendees' => true],
            ]],
        ]);

        $this->execute($list->id);

        $this->assertSame([], $this->pushedMailJobs());
        Queue::assertNothingPushed();
    }

    public function test_email_action_without_template_id_is_skipped_quietly(): void
    {
        Queue::fake();

        $key = 'test_setting_email_no_template_1';

        $list = $this->makeList(true, [
            // Sort 0: email action with no template id — early return, nothing dispatched.
            ['email', ['recipients' => ['attendees' => true]], true, 0],
            // Sort 1: sibling must still run.
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'ran'], true, 1],
        ]);

        $this->execute($list->id);

        Queue::assertNothingPushed();
        $this->assertSame('ran', $this->settingValue($key));
    }

    public function test_archive_action_copies_reservations_and_waitlist_without_clearing_sources(): void
    {
        Reservation::factory()->create(['display_name' => 'Alice R']);
        Reservation::factory()->create(['display_name' => 'Bob R']);
        WaitlistEntry::factory()->create(['display_name' => 'Carol W']);

        $name = 'Archive Test ' . $this->uniqueSuffix();
        $list = $this->makeList(true, [
            ['archive_reservation_and_waiting_list', [
                'archive_name' => $name,
                'store_emails' => true,
            ]],
        ]);

        $this->execute($list->id);

        $archive = Archive::where('name', $name)->first();
        $this->assertNotNull($archive, 'archive row should be created');
        $this->assertSame(2, ArchiveReservation::where('archive_id', $archive->id)->count());
        $this->assertSame(1, ArchiveWaitlistEntry::where('archive_id', $archive->id)->count());

        // Sources untouched when clear flags are absent.
        $this->assertDatabaseCount('reservations', 2);
        $this->assertDatabaseCount('waitlist_entries', 1);
    }

    public function test_archive_action_with_clear_flags_removes_source_rows_after_copying(): void
    {
        Reservation::factory()->create(['display_name' => 'Alice R']);
        WaitlistEntry::factory()->create(['display_name' => 'Carol W']);

        $name = 'Archive Clear ' . $this->uniqueSuffix();
        $list = $this->makeList(true, [
            ['archive_reservation_and_waiting_list', [
                'archive_name' => $name,
                'store_emails' => true,
                'clear_reservations' => true,
                'clear_waitlist' => true,
            ]],
        ]);

        $this->execute($list->id);

        $archive = Archive::where('name', $name)->first();
        $this->assertNotNull($archive);
        $this->assertSame(1, ArchiveReservation::where('archive_id', $archive->id)->count());
        $this->assertSame(1, ArchiveWaitlistEntry::where('archive_id', $archive->id)->count());

        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('waitlist_entries', 0);
    }

    /**
     * Characterization of DEFECT 1 (ActionListService.php:603): the action runs
     * Reservation::where('event_id', $event->id)->delete(), but the reservations
     * table has no event_id column. The query does NOT throw: Laravel compiles
     * the column to a double-quoted "event_id", which sqlite (documented
     * double-quoted-string misfeature) and MySQL (default sql_mode) both treat
     * as a string literal — so the WHERE compares 'event_id' = <id>, matches
     * nothing, and the delete silently removes 0 rows. The action then logs
     * "Removed 0 attendees ..." as SUCCESS; the per-action catch never fires.
     * Pinned as-is; the fix gets its own follow-up (GitHub issue drafted with
     * this suite). Limitation: a future event-scoped fix that keeps the log
     * text would still pass (seeded rows carry no event association either
     * way); the waitlist characterization test is the loud-failing one.
     */
    public function test_remove_attendees_from_reservation_list_is_a_silent_no_op(): void
    {
        $infoMessages = [];
        $errorMessages = [];
        \Log::shouldReceive('info')->andReturnUsing(function ($message = null) use (&$infoMessages) {
            $infoMessages[] = $message;
        });
        \Log::shouldReceive('error')->andReturnUsing(function ($message = null) use (&$errorMessages) {
            $errorMessages[] = $message;
        });

        $event = Event::factory()->create();
        Reservation::factory()->create(['display_name' => 'Alice R']);
        Reservation::factory()->create(['display_name' => 'Bob R']);

        $list = $this->makeList(true, [
            ['remove_attendees_from_reservation_list', ['send_notification' => false]],
        ]);

        $this->execute($list->id, ['event' => $event]);

        // Current behavior: nothing is deleted, and NO exception is thrown —
        // the unknown quoted column degrades to a never-true string comparison.
        $this->assertDatabaseCount('reservations', 2);
        $this->assertSame([], $errorMessages);
        $this->assertNotEmpty(
            array_filter($infoMessages, fn ($m) => is_string($m) && str_contains($m, 'Removed 0 attendees')),
            'Expected the action to report the no-op delete as a success log line.'
        );
    }

    /**
     * Characterization of DEFECT 2 (ActionListService.php:627): despite the
     * comment claiming "for this event", the waitlist table has no event column
     * and the action deletes ALL pending entries globally. Pinned as-is; the fix
     * belongs to the follow-up issue.
     */
    public function test_remove_attendees_from_waitlist_wipes_all_pending_entries_globally(): void
    {
        $event = Event::factory()->create();
        WaitlistEntry::factory()->create(['display_name' => 'Pending One', 'status' => 'pending']);
        WaitlistEntry::factory()->create(['display_name' => 'Pending Two', 'status' => 'pending']);
        WaitlistEntry::factory()->create(['display_name' => 'Confirmed One', 'status' => 'confirmed']);

        $list = $this->makeList(true, [
            ['remove_attendees_from_waitlist', ['send_notification' => false]],
        ]);

        $this->execute($list->id, ['event' => $event]);

        // Current behavior: every pending entry goes, regardless of event;
        // non-pending entries survive.
        $this->assertSame(0, WaitlistEntry::where('status', 'pending')->count());
        $this->assertDatabaseCount('waitlist_entries', 1);
        $this->assertDatabaseHas('waitlist_entries', ['display_name' => 'Confirmed One']);
    }

    public function test_data_portability_backup_action_creates_operation_and_queues_backup_job(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $list = $this->makeList(true, [
            ['data_portability_backup', [
                // selected_tables omitted => full discoverable set is stored.
                // NOTE: sqlite's Schema::getTableListing() returns schema-qualified
                // names ('main.reservations'), so bare-name filtering through
                // resolveSelectedTables() cannot be exercised on sqlite — that
                // filter is DataPortabilityTableService's own unit-test concern
                // (noted in TESTING_TODO.md). On MySQL (production) bare names match.
                'filename' => 'unit-backup',
            ]],
        ]);

        $this->execute($list->id, ['user' => $user]);

        $operation = DataPortabilityOperation::query()->first();
        $this->assertNotNull($operation);
        $this->assertSame('backup', $operation->type);
        $this->assertSame('queued', $operation->status);
        $this->assertSame($user->id, $operation->requested_by_user_id);
        // Default set resolved from the live schema (sqlite-qualified names).
        $this->assertNotEmpty($operation->selected_tables);
        $this->assertContains('main.reservations', $operation->selected_tables);
        $this->assertSame(['custom_filename' => 'unit-backup'], $operation->options);

        $pushed = Queue::pushedJobs()[RunDatabaseBackupJob::class] ?? [];
        $this->assertCount(1, $pushed);
        $this->assertSame('data-portability', $pushed[0]['queue']);
        $this->assertSame(
            $operation->id,
            (new \ReflectionProperty(RunDatabaseBackupJob::class, 'operationId'))->getValue($pushed[0]['job'])
        );
    }

    public function test_data_portability_transport_action_creates_operation_and_queues_transport_job(): void
    {
        Queue::fake();

        $profile = DataPortabilityTransportProfile::create([
            'name' => 'Unit Transport',
            'target_base_url' => 'https://transport.example.test',
            'target_api_token' => 'token',
            'is_active' => true,
            'timeout_seconds' => 30,
        ]);

        $list = $this->makeList(true, [
            ['data_portability_transport', [
                'transport_profile_id' => $profile->id,
                'restore_mode' => 'upsert',
            ]],
        ]);

        $this->execute($list->id);

        $operation = DataPortabilityOperation::query()->first();
        $this->assertNotNull($operation);
        $this->assertSame('transport', $operation->type);
        $this->assertSame('queued', $operation->status);
        $this->assertSame('upsert', $operation->restore_mode);
        $this->assertSame($profile->id, $operation->options['transport_profile_id']);
        $this->assertSame('direct_payload', $operation->options['delivery_mode']);
        // No selected_tables in config => full discoverable set (non-empty).
        $this->assertNotEmpty($operation->selected_tables);

        $pushed = Queue::pushedJobs()[RunDatabaseTransportJob::class] ?? [];
        $this->assertCount(1, $pushed);
        $this->assertSame('data-portability', $pushed[0]['queue']);
    }

    public function test_data_portability_transport_action_with_missing_profile_fails_but_list_continues(): void
    {
        Queue::fake();

        $key = 'test_setting_transport_missing_profile_1';

        $list = $this->makeList(true, [
            // Sort 0: nonexistent profile id — action throws InvalidArgumentException,
            // swallowed by the per-action catch; no operation row may be created.
            ['data_portability_transport', ['transport_profile_id' => 999999], true, 0],
            // Sort 1: must still run.
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'ran'], true, 1],
        ]);

        $this->execute($list->id);

        $this->assertNull(DataPortabilityOperation::query()->first());
        Queue::assertNothingPushed();
        $this->assertSame('ran', $this->settingValue($key));
    }

    public function test_wait_action_with_zero_seconds_skips_and_list_continues(): void
    {
        $key = 'test_setting_wait_zero_1';

        $list = $this->makeList(true, [
            // Sort 0: seconds=0 — explicit skip, no sleep.
            ['wait_n_seconds', ['seconds' => 0], true, 0],
            // Sort 1: must still run (proves the wait action did not block or fail).
            ['change_setting', ['setting_key' => $key, 'setting_value' => 'after-wait'], true, 1],
        ]);

        $this->execute($list->id);

        $this->assertSame('after-wait', $this->settingValue($key));
    }

    public function test_remove_mail_validation_ip_rate_limits_deletes_only_unexpired_prefixed_keys(): void
    {
        // Production default store is redis (unavailable in tests); the service is
        // constructed per action via app(), so overriding the config here points it
        // at the database cache store and makes the sweep fully deterministic.
        config(['ratelimit.store' => 'database']);

        $prefix = (string) config('cache.prefix', '');

        // NOTE: build each expiration from a fresh now() — Carbon's addHour()/
        // subHour() mutate in place, so reusing one $now shifts every later row.
        DB::table('cache')->insert([
            [
                'key' => $prefix . 'email_validation_rate:10.0.0.1',
                'value' => serialize('1'),
                'expiration' => now()->addHour()->getTimestamp(),
            ],
            [
                'key' => $prefix . 'email_validation_other:10.0.0.2',
                'value' => serialize('1'),
                'expiration' => now()->addHour()->getTimestamp(),
            ],
            [
                'key' => $prefix . 'email_validation_rate:10.0.0.3',
                'value' => serialize('1'),
                // Expired — findKeys filters expiration >= now, so this row is
                // NOT swept and stays behind (current behavior, pinned here).
                'expiration' => now()->subHour()->getTimestamp(),
            ],
        ]);

        $list = $this->makeList(true, [
            ['remove_mail_validation_ip_rate_limits', []],
        ]);

        $this->execute($list->id);

        // Unexpired rate-limit key deleted...
        $this->assertDatabaseMissing('cache', ['key' => $prefix . 'email_validation_rate:10.0.0.1']);
        // ...other-prefix key untouched...
        $this->assertDatabaseHas('cache', ['key' => $prefix . 'email_validation_other:10.0.0.2']);
        // ...expired rate-limit key left behind (excluded from the sweep).
        $this->assertDatabaseHas('cache', ['key' => $prefix . 'email_validation_rate:10.0.0.3']);
    }

    public function test_admin_execute_endpoint_queues_job_with_selected_action_ids(): void
    {
        Queue::fake();

        $list = $this->makeList(true, [
            ['change_setting', ['setting_key' => 'test_endpoint_a_1', 'setting_value' => 'a']],
            ['change_setting', ['setting_key' => 'test_endpoint_b_1', 'setting_value' => 'b']],
        ]);
        $actions = ActionListAction::where('action_list_id', $list->id)->orderBy('sort_order')->get();
        $this->assertCount(2, $actions);

        $response = $this->withHeaders($this->apiHeaders($this->createApiUser('admin')))
            ->postJson('/api/admin/action-lists/' . $list->id . '/execute', [
                'action_ids' => [$actions[0]->id],
            ]);

        $response->assertOk();
        $this->assertTrue($response->json('success'));

        Queue::assertPushed(ExecuteActionListJob::class, function (ExecuteActionListJob $job) use ($list, $actions) {
            return $job->actionListId === $list->id
                && $job->actionIds === [$actions[0]->id]
                && $job->context === [];
        });
    }

    public function test_admin_execute_endpoint_returns_404_for_unknown_list(): void
    {
        $response = $this->withHeaders($this->apiHeaders($this->createApiUser('admin')))
            ->postJson('/api/admin/action-lists/999999/execute');

        $response->assertNotFound();
        $this->assertSame('Action list not found', $response->json('message'));
    }

    public function test_moderation_execute_respects_moderation_selectable_flag(): void
    {
        $moderator = $this->createApiUser('moderator');

        // List A: not selectable by moderation => 403, nothing executes.
        $blocked = $this->makeList(true, [
            ['change_setting', ['setting_key' => 'test_endpoint_blocked_1', 'setting_value' => 'blocked']],
        ], false);

        $this->withHeaders($this->apiHeaders($moderator))
            ->postJson('/api/admin/moderation-dashboard/action-list/' . $blocked->id . '/execute')
            ->assertForbidden();

        $this->assertNull($this->settingValue('test_endpoint_blocked_1'));

        // List B: selectable => synchronous execution side effect.
        $allowed = $this->makeList(true, [
            ['change_setting', ['setting_key' => 'test_endpoint_allowed_1', 'setting_value' => 'mod-ran']],
        ], true);

        $response = $this->withHeaders($this->apiHeaders($moderator))
            ->postJson('/api/admin/moderation-dashboard/action-list/' . $allowed->id . '/execute');

        $response->assertOk();
        $this->assertTrue($response->json('success'));
        $this->assertSame('mod-ran', $this->settingValue('test_endpoint_allowed_1'));
    }
}