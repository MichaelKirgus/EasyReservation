# Action-List Execution Test Suite — Design (approved 2026-12-18)

## Intent

Close the biggest test-coverage gap in EasyReservation: `ActionListService::executeActionList()`
and `ExecuteActionListJob` — the engine that sends emails, fires webhooks, and mutates/deletes
data — have zero execution-behavior tests. Only CRUD and "job was queued" assertions exist today.

## Goals

- Pin the execution behavior of all 11 action types via service-level feature tests.
- Cover the two execution entry points: admin execute endpoint (queue dispatch) and
  moderation-dashboard execute (synchronous, `moderation_selectable` gate).
- Characterization-test the two broken `remove_*` actions; file a GitHub issue for the fix.

## Non-goals

- No production code changes (behavior is characterized, not fixed — pending the issue).
- `PurgeController` (separate gap), real-sleep testing of `wait_n_seconds`,
  `MailTransportService` failover internals, frontend tests.

## Constraints

- Tests run on SQLite in-memory via `RefreshDatabase`; suite must stay ~15-20 s.
- No Redis: mail accounts use `rate_limit_enabled=false`; cache store is `array`.
- External effects faked: `Mail::fake()`, `Http::fake()`, `Queue::fake()`.
- Commits only on explicit user authorization.

## Approaches considered

1. **Service-level characterization + endpoint dispatch tests (chosen).** Calls
   `ActionListService::executeActionList()` directly (synchronous), asserts side effects
   with Laravel fakes. Fast, deterministic, matches existing test style.
2. API-only tests through the execute endpoints — rejected: moderation path runs sync but
   admin path only queues, so side-effect coverage would need queue flushing anyway;
   service level is the honest unit.
3. Job-level unit tests with mocked services — rejected by TDD skill's
   "assert real behavior, not mock behavior"; the job is a thin wrapper, one dispatch
   assertion covers it.

## Design

New file `backend/tests/Feature/ActionListExecutionTest.php`:

1. Inactive action list → nothing happens
2. Disabled action skipped, enabled sibling runs
3. `change_setting` → setting stored, readable via SettingsService
4. `webhook` → recorded POST: URL, template payload, context merge, placeholder
   resolution; `payload_override` wins
5. `webhook` w/ missing template → action fails, list continues
6. `email` → recipients from reservations + waitlist + custom + admin/moderator roles;
   `Mail::assertSent`; template w/o transport group → recipients skipped (guard pinned)
7. `archive_reservation_and_waiting_list` → archive created, rows archived,
   `clear_reservations`/`clear_waitlist` delete live data
8. `change_default_guest_token` → guest user token updated (fixed + random)
9. `data_portability_backup`/`_transport` → operation created, job queued (Queue::fake);
   transport w/ missing profile fails gracefully
10. `wait_n_seconds` (0) → skipped without sleeping
11. `remove_mail_validation_ip_rate_limits` → cache keys forgotten
12. Unknown action type → caught, list continues
13. `action_ids` selection filter → only selected actions run
14. **Characterization:** `remove_attendees_from_reservation_list` queries nonexistent
    `reservations.event_id` → always throws, swallowed by per-action try/catch;
    reservations survive
15. **Characterization:** `remove_attendees_from_waitlist` deletes ALL pending entries
    globally (no event scoping exists in schema)

Plus endpoint tests: `POST /admin/action-lists/{id}/execute` (admin queues
`ExecuteActionListJob` with correct ids; 404 unknown list) and moderation-dashboard
execute (`moderation_selectable` false → 403; true → synchronous run).

Test-infra fix: `ActionListActionFactory::settingAction()`/`webhookAction()` states use
config keys (`setting_name`/`value`, `url`) that don't match the service contract
(`setting_key`/`setting_value`, `webhook_template_id`); zero tests use them — align or drop.

## Known bugs → GitHub issue

- `ActionListService::executeRemoveAttendeesFromReservationListAction()` (line ~603):
  `Reservation::where('event_id', ...)` — column does not exist on `reservations`
  (no migration, no Event relation). Action can never succeed; failure is silent.
- `ActionListService::executeRemoveAttendeesFromWaitlistAction()`: deletes all pending
  `waitlist_entries` regardless of event; comment claims event scope. Reservations and
  waitlist entries have no event association at all — fix requires a product decision.

## Follow-up

After approval of this doc: write implementation plan (superpowers:writing-plans),
then execute TDD-style (run each test, verify failures are meaningful, full suite green),
then create the GitHub issue.