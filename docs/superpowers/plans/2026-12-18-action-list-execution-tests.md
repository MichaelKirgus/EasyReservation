# Action-List Execution Test Suite Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Pin the execution behavior of `ActionListService::executeActionList()` / `ExecuteActionListJob` (all 11 action types + both execute endpoints) with characterization feature tests, including two intentionally-broken `remove_*` actions.

**Architecture:** One new feature test file calling the service directly (synchronous) with Laravel fakes (`Mail::fake`, `Http::fake`, `Queue::fake`), plus endpoint tests for the admin (queue-dispatch) and moderation-dashboard (synchronous, flag-gated) execute routes. No production code changes; two dead factory states get aligned with the service contract.

**Tech Stack:** Laravel 12, PHPUnit (bare `vendor/bin/phpunit`), SQLite in-memory via `RefreshDatabase`, executed in the devvm sandbox (`php:8.3-cli` container).

**Spec:** `docs/superpowers/specs/2026-12-18-action-list-execution-tests-design.md`

## Global Constraints

- **No production code changes.** Tests characterize existing behavior only.
- **No commits or pushes without explicit user authorization** (project rule). Steps end at verification.
- Tests run in the devvm sandbox — the workstation checkout has no `vendor/`. Sync + run commands:
  - Sync: `cd /opt/data/EasyReservation && tar cz backend/tests backend/database/factories | ssh devvm 'tar xzf - -C /tmp/er-test'`
  - Single file: `ssh devvm 'docker run --rm -v /tmp/er-test:/work -w /work/backend -e APP_ENV=testing php:8.3-cli php vendor/bin/phpunit tests/Feature/ActionListExecutionTest.php'`
  - Full suite: same, without the file argument (~15-25 s).
- **Characterization adaptation of TDD:** these tests document *existing* behavior, so the expected result of every run step is PASS. An unexpected failure is a behavior discovery, not a test bug to weaken: investigate with superpowers:systematic-debugging, then re-derive the assertion from sandbox-verified behavior. Task 8 includes mutation checks proving the key tests are not vacuous.
- Test env facts (from `phpunit.xml`): `DB_CONNECTION=sqlite :memory:`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`, `MAIL_MAILER=array`, `SESSION_DRIVER=array`.

## Review Focus

1. **Vacuous pass via wrong config shape** — an action silently skipped (e.g. `template_id` misspelled) makes "no side effect" assertions pass trivially. Every positive test MUST assert a concrete side effect (DB row, exact mail count, recorded HTTP request); never assert only absence.
2. **Mail assertions passing without SendMailJob running** — assert exact `Mail::assertSent` counts per recipient email, not "some mail was sent".
3. **Characterization staleness** — if someone later fixes a broken `remove_*` action, the tests must fail loudly: assert the exact broken outcome (reservations survive; ALL pending waitlist entries wiped), never something vague.
4. **Swallowed exceptions hiding sibling breakage** — every failure-path test includes a sibling action that MUST still execute (proves the per-action try/catch kept the list going).
5. **Cross-test pollution** — `change_setting` writes real `Setting` rows; the rate-limit test flips `ratelimit.store` to `database`. `RefreshDatabase` + per-test app rebuild isolate these; never share state via static helpers.

---

### Task 1: Test file scaffold + execution semantics

**Files:**
- Create: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: `App\Services\ActionListService::executeActionList(int $actionListId, array $context = [], ?array $actionIds = null): void`; `App\Models\ActionList` (fillable: `name`, `description`, `active`, `moderation_selectable`); `App\Models\ActionListAction` (fillable: `action_list_id`, `type`, `config` (array cast), `enabled`, `sort_order`); `Tests\TestCase::createApiUser(string $role, array $attributes = [])`, `::apiHeaders(User)`.
- Produces: the test class + a private helper `makeList(bool $active = true, array $actions = []): ActionList` and `addAction(ActionList $list, string $type, array $config, bool $enabled = true, int $sortOrder = 0): ActionListAction` used by all later tasks.

- [ ] **Step 1: Write the scaffold + 4 semantics tests**

```php
<?php

namespace Tests\Feature;

use App\Models\ActionList;
use App\Models\ActionListAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActionListExecutionTest extends TestCase
{
    use RefreshDatabase;

    private function makeList(bool $active = true, array $actions = []): ActionList { /* ActionList::create(['name' => ..., 'active' => $active, 'moderation_selectable' => true]) then addAction for each */ }

    private function addAction(ActionList $list, string $type, array $config, bool $enabled = true, int $sortOrder = 0): ActionListAction { /* ActionListAction::create([...]) */ }

    // test_inactive_action_list_is_skipped:
    //   list active=false with one enabled change_setting action (config setting_key/setting_value)
    //   executeActionList($list->id); assertDatabaseMissing('settings', ['name' => <key>])

    // test_disabled_action_is_skipped_while_enabled_sibling_runs:
    //   two change_setting actions, sort_order 0 disabled / 1 enabled, distinct keys
    //   assertDatabaseHas only for the enabled key

    // test_unknown_action_type_is_logged_and_list_continues:
    //   action type 'totally_bogus' sort_order 0 + change_setting sort_order 1
    //   assertDatabaseHas for the setting key (proves continuation past the thrown InvalidArgumentException)

    // test_selected_action_ids_filter_limits_execution:
    //   three change_setting actions (keys a/b/c); executeActionList with actionIds=[middle id]
    //   assertDatabaseHas middle only; a and c missing
}
```

Config shape for `change_setting` (exact, per `ActionListService::executeChangeSettingAction`): `['setting_key' => '<key>', 'setting_value' => '<value>']`. Use unique key names per test (e.g. `test_setting_<method>_1`).

- [ ] **Step 2: Sync + run the file**

Run the single-file command from Global Constraints.
Expected: `OK (4 tests, ... assertions)`. Any failure → systematic-debugging; do not weaken assertions.

---

### Task 2: `change_setting` + `change_default_guest_token`

**Files:**
- Modify: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: Task 1 helpers; `App\Models\Setting` (`getValueAttribute` decrypts when `is_encrypted`; `setValueAttribute` encrypts names in `config('encrypted-settings.fields')`); `App\Services\SettingsService::get(string $key, $default = null)`; `App\Models\User` role `guest` (`User::factory()->guest()` sets role+active+api_token).

- [ ] **Step 1: Write 3 tests**

```php
// test_change_setting_action_creates_and_updates_setting:
//   pre-create Setting name=<key> value='old' (via Setting::updateOrCreate or setSetting helper in TestCase)
//   execute change_setting action with new value; assert via app(SettingsService::class)->get(<key>) === '<new>'
//   and assertDatabaseHas('settings', ['name' => <key>]) — value column holds raw (possibly encrypted) text,
//   so read back through the model: Setting::where('name', <key>)->first()->value === '<new>'

// test_change_default_guest_token_action_sets_fixed_token:
//   $guest = User::factory()->guest()->create();
//   action config: ['use_random_token' => false, 'token_value' => 'guesttoken123']
//   after execute: $guest->refresh(); assert api_token === 'guesttoken123' and api_token_is_hashed === false

// test_change_default_guest_token_random_variant_produces_lowercase_alnum:
//   config: ['use_random_token' => true, 'random_length' => 8]
//   after execute: token matches /^[a-z0-9]{8}$/ (generator clamps length to 1..8)
```

Note: `resolveDefaultGuestUser()` prefers setting `site_guest_user_id`, else newest active guest. Seed exactly one guest user to keep it deterministic.

- [ ] **Step 2: Sync + run the file**

Expected: `OK (7 tests, ...)` cumulative.

---

### Task 3: `webhook` action

**Files:**
- Modify: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: `App\Models\WebhookTemplate` (fillable: `name`, `description`, `url`, `payload_template` (JSON string), `headers_template`); `Illuminate\Support\Facades\Http` (`Http::fake(['*' => Http::response([], 200)])`, `Http::assertSent`); `Event::factory()` (default: active, `start_at` = now+7d → appears in `PlaceholderService` upcoming events → `{{event_title}}` resolves); context `['event' => $event]` passed to `executeActionList`.
- Produces: webhook action config contract: `['webhook_template_id' => <id>, 'payload_override' => <array|null>]`.

- [ ] **Step 1: Write 3 tests**

```php
// test_webhook_action_posts_template_payload_with_context_and_resolved_placeholders:
//   Http::fake(['*' => Http::response(['ok' => true], 200)]);
//   template: url 'https://hook.example.test/incoming', payload_template '{"event_title":"{{event_title}}","ping":"pong"}'
//   $event = Event::factory()->create(); action config ['webhook_template_id' => $template->id]
//   executeActionList($list->id, ['event' => $event]);
//   Http::assertSent(function ($request) use ($event) {
//       return $request->url() === 'https://hook.example.test/incoming'
//           && $request['event_title'] === $event->title
//           && $request['ping'] === 'pong'
//           && $request['event']['id'] === $event->id;   // context merge adds event block
//   });

// test_webhook_action_payload_override_replaces_template_payload:
//   config payload_override ['custom' => 'yes']; assert request has 'custom' and NOT 'ping'

// test_webhook_action_with_missing_template_fails_but_list_continues:
//   action 1: webhook with webhook_template_id 999999 (throws RuntimeException, swallowed)
//   action 2 (sort_order 1): change_setting
//   assertDatabaseHas for the setting key (sibling ran)
```

- [ ] **Step 2: Sync + run the file**

Expected: `OK (10 tests, ...)`.

---

### Task 4: `email` action

**Files:**
- Modify: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: `Mail` facade (`Mail::fake()`, `Mail::assertSent`, `Mail::assertNothingSent`); `App\Models\EmailTemplate` factory (`->withTransportGroup($group)`, fields `subject`/`body` — use plain tokens `{{name}}`/`{{email}}`, NOT the factory default `{{ display_name }}` which is not a replacement key); `MailTransportGroup::factory()` (`failover_strategy` sequential, `max_retries_per_account` 3); `MailAccount::factory()` (`rate_limit_enabled` false by default → no Redis); `MailGroupAccount::factory()->assign($group, $account)`; `Reservation::factory()`, `WaitlistEntry::factory()` (status pending), `User::factory()->withRole('admin')` (set `email` explicitly).
- Email action config contract (per `executeEmailAction`): `['template_id' => <id>, 'recipients' => ['attendees' => bool, 'waitlist' => bool, 'admins' => bool, 'moderators' => bool, 'custom' => 'a@x.test, b@y.test']]`.
- Key mechanics: `EmailBroadcastService::queueBroadcast` → per recipient `MailTransportService::sendWithFailover` → `SendMailJob::dispatch` (sync queue → inline) → `Mail::mailer($name)->send(...)` (captured by `Mail::fake`). Template WITHOUT `transport_group_id` → every recipient skipped with a log error (guard to pin). Missing `template_id` in config → action returns early.

- [ ] **Step 1: Write a private setup helper + 3 tests**

```php
// helper: mailTransportSetup(): array{group, account, template}
//   $group = MailTransportGroup::factory()->create();
//   $account = MailAccount::factory()->create();               // rate_limit_enabled=false
//   MailGroupAccount::factory()->assign($group, $account)->create();
//   $template = EmailTemplate::factory()->withTransportGroup($group)->create([
//       'subject' => 'Hello {{name}}', 'body' => 'You are {{email}}',
//   ]);

// test_email_action_sends_to_all_configured_recipient_classes:
//   Mail::fake();
//   2 reservations (factory), 1 pending waitlist entry, 1 admin user w/ email,
//   custom recipients 'first@custom.test,not-an-email,second@custom.test' (invalid one filtered)
//   config recipients: attendees, waitlist, admins, custom all true
//   executeActionList;
//   Mail::assertSentCount(5);                                  // 2 + 1 + 1 admin + 2 valid custom
//   Mail::assertSent(fn ($mail) => $mail->hasTo('<reservation email>'));  // spot-check each class
//   Mail::assertSent(fn ($mail) => str_contains($mail->subject, 'Hello ') && !str_contains($mail->subject, '{{name}}')); // rendered

// test_email_action_skips_every_recipient_when_template_has_no_transport_group:
//   template WITHOUT transport group + 1 reservation; Mail::fake(); execute
//   Mail::assertNothingSent();

// test_email_action_without_template_id_is_skipped_quietly:
//   action config ['recipients' => ['attendees' => true]] (no template_id) + sibling change_setting
//   Mail::assertNothingSent(); assertDatabaseHas for sibling key (continuation)
```

- [ ] **Step 2: Sync + run the file**

Expected: `OK (13 tests, ...)`.

---

### Task 5: `archive_reservation_and_waiting_list` + the two broken `remove_*` actions (characterization)

**Files:**
- Modify: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: `App\Models\Archive` (table `archives`), `ArchiveReservation` (table `archive_reservations`), `ArchiveWaitlistEntry` (table `archive_waitlist_entries`); action config: `['archive_name' => '<string, placeholders resolved>', 'archive_description' => ?, 'store_emails' => ?, 'clear_reservations' => bool, 'clear_waitlist' => bool]`.
- **Characterization targets (verified facts, cite in test docblocks + link the follow-up issue):**
  - `executeRemoveAttendeesFromReservationListAction` runs `Reservation::where('event_id', $event->id)->delete()` — column `event_id` does NOT exist on `reservations` (no migration adds it; Event has no relation) → SQL error every time, swallowed by the per-action try/catch. Reservations always survive.
  - `executeRemoveAttendeesFromWaitlistAction` runs `WaitlistEntry::where('status', 'pending')->delete()` — NO event scoping (comment lies; no event column exists). ALL pending entries are wiped regardless of context.

- [ ] **Step 1: Write 4 tests**

```php
// test_archive_action_archives_reservations_and_waitlist_without_clearing:
//   2 reservations + 1 waitlist entry; config ['archive_name' => 'Nightly Archive']
//   after execute: assertDatabaseHas('archives', ['name' => 'Nightly Archive']);
//   assertDatabaseCount('archive_reservations', 2); assertDatabaseCount('archive_waitlist_entries', 1);
//   assertDatabaseCount('reservations', 2); assertDatabaseCount('waitlist_entries', 1);  // live data intact

// test_archive_action_clear_flags_delete_live_data:
//   config adds 'clear_reservations' => true, 'clear_waitlist' => true
//   assertDatabaseCount('reservations', 0); assertDatabaseCount('waitlist_entries', 0);
//   archive rows still present (2 / 1)

// test_characterization_remove_attendees_from_reservation_list_fails_silently:
//   // BUG: queries nonexistent reservations.event_id — action can never succeed. See follow-up issue.
//   $event = Event::factory()->create(); 2 reservations exist
//   executeActionList($list->id, ['event' => $event]) with the remove_attendees_from_reservation_list action
//   + sibling change_setting (sort_order after)
//   assertDatabaseCount('reservations', 2);            // nothing deleted — pinned broken behavior
//   assertDatabaseHas for sibling key                  // list continued

// test_characterization_remove_attendees_from_waitlist_wipes_all_pending_entries:
//   // BUG: deletes ALL pending waitlist entries globally; no event scoping exists. See follow-up issue.
//   3 pending entries + 1 entry with status 'promoted'
//   execute with event context + the remove_attendees_from_waitlist action
//   assertDatabaseCount('waitlist_entries', 1);        // only the promoted one survives
//   assertDatabaseMissing('waitlist_entries', ['status' => 'pending']);
```

- [ ] **Step 2: Sync + run the file**

Expected: `OK (17 tests, ...)`.

---

### Task 6: `data_portability_*`, `wait_n_seconds`, `remove_mail_validation_ip_rate_limits`

**Files:**
- Modify: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: `Queue` facade (`Queue::fake()`, `assertPushed(RunDatabaseBackupJob::class, fn ($job) => ...)` — job ctor takes `int $operationId`, dispatched `->onQueue('data-portability')` from `config('data-portability.queue')`); `App\Models\DataPortabilityOperation` (created with `type` backup/transport, `status` 'queued', `selected_tables`, `options`); `App\Models\DataPortabilityTransportProfile`; `App\Services\RateLimitCacheService` (ctor: store = `config('ratelimit.store') ?? config('cache.default')`; `put(string $key, $value, $ttl)`, `forgetByPrefix(string $prefix): int` — key discovery is driver-aware; with the **array** store it falls through to database key discovery and finds nothing, so this test MUST run with `config(['cache.default' => 'database'])` set BEFORE the action resolves the service; the `cache` table exists via migration `0001_01_01_000001_create_cache_table.php`).
- `wait_n_seconds` config: `['seconds' => int]`; 0 → skipped without sleeping (clamp 0..3600).

- [ ] **Step 1: Write 4 tests**

```php
// test_data_portability_backup_action_creates_operation_and_queues_backup_job:
//   Queue::fake(); action config ['selected_tables' => null, 'filename' => 'nightly.zip']
//   after execute: $op = DataPortabilityOperation::first(); assert type 'backup', status 'queued';
//   Queue::assertPushedOn('data-portability', RunDatabaseBackupJob::class);

// test_data_portability_transport_action_with_missing_profile_fails_gracefully:
//   Queue::fake(); config ['transport_profile_id' => 999999] + sibling change_setting
//   assertDatabaseMissing('data_portability_operations');   // nothing created (throw before create)
//   assertDatabaseHas for sibling key                       // list continued

// test_wait_n_seconds_with_zero_is_skipped:
//   action seconds=0 + sibling change_setting; assert sibling ran (no observable sleep side effect)

// test_remove_mail_validation_ip_rate_limits_action_deletes_only_matching_prefix:
//   config(['cache.default' => 'database']);
//   $rl = app(RateLimitCacheService::class);
//   $rl->put('email_validation_rate:1.2.3.4:2026010101', 1, 3600);
//   $rl->put('email_validation_rate:5.6.7.8:2026010101', 1, 3600);
//   $rl->put('login:1.2.3.4', 1, 3600);                      // different prefix must survive
//   execute the remove_mail_validation_ip_rate_limits action
//   assertNull($rl->get('email_validation_rate:1.2.3.4:2026010101'));
//   assertNull($rl->get('email_validation_rate:5.6.7.8:2026010101'));
//   assertNotNull($rl->get('login:1.2.3.4'));
```

- [ ] **Step 2: Sync + run the file**

Expected: `OK (21 tests, ...)`.

---

### Task 7: Execute endpoints (admin queue-dispatch + moderation flag gate)

**Files:**
- Modify: `backend/tests/Feature/ActionListExecutionTest.php`

**Interfaces:**
- Consumes: routes `POST /api/admin/action-lists/{id}/execute` (validation: `action_ids` nullable array of ints; dispatches `ExecuteActionListJob($id, [], $actionIds)`; 404 JSON for unknown id) and `POST /api/admin/moderation-dashboard/action-list/{id}/execute` (middleware `role:moderator,admin,superadmin`; 403 unless `moderation_selectable`; runs `ActionListService::executeActionList($id)` SYNCHRONOUSLY); `App\Jobs\ExecuteActionListJob` (public props `$actionListId`, `$context`, `$actionIds`).
- Auth pattern from existing tests: `$this->withHeaders($this->apiHeaders($this->createApiUser('admin')))->postJson(...)`.

- [ ] **Step 1: Write 3 tests**

```php
// test_admin_execute_endpoint_queues_job_with_selected_action_ids:
//   Queue::fake(); list with 2 actions; POST execute with ['action_ids' => [$first->id]]
//   assertOk + json success true;
//   Queue::assertPushed(ExecuteActionListJob::class, fn ($job) =>
//       $job->actionListId === $list->id && $job->actionIds === [$first->id]);

// test_admin_execute_endpoint_returns_404_for_unknown_list:
//   POST /api/admin/action-lists/999999/execute → assertNotFound

// test_moderation_execute_respects_moderation_selectable_flag:
//   $mod = createApiUser('moderator');
//   list A moderation_selectable=false → POST moderation endpoint → assertForbidden
//   list B moderation_selectable=true + change_setting action → POST → assertOk
//     + assertDatabaseHas for the setting key (synchronous execution side effect)
```

- [ ] **Step 2: Sync + run the file**

Expected: `OK (24 tests, ...)`.

---

### Task 8: Factory alignment, full suite, mutation honesty checks, GitHub issue

**Files:**
- Modify: `backend/database/factories/ActionListActionFactory.php`
- External: GitHub issue on `MichaelKirgus/EasyReservation`

**Interfaces:**
- `ActionListActionFactory` states to align with the service contract (currently used by ZERO tests — verified):
  - `settingAction(string $name, mixed $value)`: config must be `['setting_key' => $name, 'setting_value' => $value]` (today: `setting_name`/`value` — wrong).
  - `webhookAction(string $url)`: service reads `webhook_template_id`, not `url` — change signature to `webhookAction(WebhookTemplate $template)` with config `['webhook_template_id' => $template->id]`.
  - `emailAction(EmailTemplate $template)`: config must be `['template_id' => $template->id, 'recipients' => ['attendees' => true]]` (today: `audience` key the service ignores).

- [ ] **Step 1: Fix the three factory states** (test infra only; no test currently depends on the old shapes)

- [ ] **Step 2: Full suite in sandbox**

Run the full-suite command (Global Constraints). Expected: `OK (244 + 24 = 268 tests, ...)` with zero failures/warnings. Report any pre-existing failure by name (TDD skill: a red test scrolled past must be reported).

- [ ] **Step 3: Mutation honesty checks (adapted RED phase)**

Prove the characterization tests are not vacuous — mutate setup, expect failure, revert:
1. In `test_characterization_remove_attendees_from_waitlist_wipes_all_pending_entries`: change the seed to 2 pending entries and the assertion to `assertDatabaseCount('waitlist_entries', 2)` → run → MUST FAIL → revert.
2. In `test_webhook_action_posts_template_payload_with_context_and_resolved_placeholders`: change the asserted URL to a wrong host → run → MUST FAIL → revert.
Document both observed failures in the final report (this is the "watched it fail" evidence for the characterization tests).

- [ ] **Step 4: Create the GitHub issue (user-approved)**

`gh issue create --repo MichaelKirgus/EasyReservation` — title: "Action-list `remove_attendees_*` actions are broken: nonexistent `event_id` column + unscoped waitlist wipe". Body: the two verified facts from Task 5 (with file/line references `ActionListService.php` ~603 and ~628), the characterization test names pinning current behavior, and the open product question (reservations/waitlist have NO event association in the schema — intended semantics needs a decision). Label `bug` if it exists, else no label.
**If `api.github.com` is unreachable from this container (it timed out once during survey), report the blocker honestly with the ready-to-paste issue body — do not claim the issue exists without a verified issue number/URL.**

- [ ] **Step 5: Update `TESTING_TODO.md`**

Mark the covered roadmap items: "Action-list execution for email, webhook, setting-change, archive..." (execution part), note the two `remove_*` actions as characterized-broken pending the issue. Do NOT commit (user authorization required).

---

## Self-review notes

- Spec coverage: all 15 design items map to Tasks 1-7; endpoint tests → Task 7; factory fix + issue + roadmap update → Task 8. ✓
- Type consistency: `makeList`/`addAction` helpers defined in Task 1, consumed by all later tasks; config shapes copied verbatim from `ActionListService` source. ✓
- No commit steps by design (global constraint); Step 5 of Task 8 explicitly forbids committing. ✓