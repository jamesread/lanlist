# OliveTin: "add your upcoming events" nag emails

`scripts/run-event-nags.php` emails the associated users of organizers that have no upcoming events, asking
them to add their next event. It replaces moderators nagging by hand (the old "Nag to add recent events" email
template on the user page has been removed). The code is in `public/includes/functionality/event_nags.php`.

## Who is emailed

- **Organizers:** not marked stale, no events starting in the future, at least one associated user. Published
  and unpublished organizers alike. The least recently nagged go first.
- **Users:** the organizer's associated users (`users.organization`) with a valid email, except users who:
  - set organizer update emails to "never";
  - are dormant: no login for 3+ years, or never logged in;
  - were nagged in the last 30 days;
  - got a post-event reminder in the last 30 days (both emails say "add your next event").
- Never the organizer's generic email.
- At most 25 organizers per run, so a backlog goes out over several days.

Each email is recorded in `organizer_event_nags` (migration 21) and logged as `EVENT_NAG_EMAIL` against the
organizer. The moderator panel (random queue and organizer page) shows the last nag and who the next run will
email, or why not.

## Config (`public/includes/config.php`)

```php
define('EVENT_NAGS', true); // unset or false = every run is a dry run
```

Without it the script only prints who it would email. A dry run sends nothing and writes nothing, not even an
`async_jobs` row. To check before switching it on:

```sh
php scripts/run-event-nags.php --dry-run
```

## OliveTin actions (add to `30-lanlist-actions.yaml` in the GitOps repo)

```yaml
  # Scheduled: "add your upcoming events" nag emails. After the 09:00 post-event reminders,
  # so users who just got a reminder are skipped. Sends only when EVENT_NAGS is true in config.php.
  - title: Send lanlist event nags
    id: lanlist-event-nags
    shell: /var/www/html/lanlist-prod/scripts/run-event-nags.php
    timeout: 900
    maxConcurrent: 1
    execOnCron:
      - "0 10 * * *"

  # Manual: print who the nag job would email now, sending and recording nothing.
  - title: Preview lanlist event nags (dry run)
    id: lanlist-event-nags-dry-run
    shell: /var/www/html/lanlist-prod/scripts/run-event-nags.php --dry-run
    timeout: 300
    maxConcurrent: 1
```

The scheduled action can also be started by hand from OliveTin to run outside its schedule.

## Runtime

- PHP CLI with the same `includes/config.php` and DB credentials as the web app. Emails are sent inline, like
  the newsletter and the post-event reminders.
- Migration `database/mysql/21.organizer_event_nags.sql` must be applied first.
- **Background jobs** (`listSchedulerTasks.php`) lists each real run as `event_nags` ("Nag organizers to add
  events"), with its summary: organizers considered and emailed, emails sent, users skipped by reason, and
  whether the per-run cap was reached.
