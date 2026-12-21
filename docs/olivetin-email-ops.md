# OliveTin: queued email delivery

Web requests no longer talk to SMTP when `EMAIL_DELIVERY` is `'olivetin'`. `sendEmail()` inserts a row into
`email_outbox` and returns. After the response has been sent, the request starts the OliveTin action
`lanlist-send-email` once, with an `async_jobs` id. `scripts/run-email-send.php` then delivers every pending
row. A scheduled copy of the action runs every 5 minutes as a safety net, for example when the dispatch
failed or OliveTin was down.

CLI scripts (newsletter, post-event reminders and the sender itself) always send inline, because they already run
inside OliveTin.

## Config (`public/includes/config.php`)

```php
define('EMAIL_DELIVERY', 'olivetin');                     // 'sync' (default when unset) = send during the page load
// define('OLIVETIN_BINDING_EMAIL_SEND', 'lanlist-send-email'); // optional; this is the default
```

`OLIVETIN_BASE_URL` and `OLIVETIN_API_KEY` must already be set (same as the favicon job). Set
`EMAIL_DELIVERY` back to `'sync'` (or remove it) to roll back instantly. Anything still pending is sent
by the scheduled action.

## OliveTin actions (add to `30-lanlist-actions.yaml` in the GitOps repo)

```yaml
  # On-demand: web requests that queued email (sendEmail() -> email_outbox) dispatch this once per
  # request with an async_jobs id. The id MUST remain "lanlist-send-email" — it is
  # OLIVETIN_BINDING_EMAIL_SEND (default) in lanlist's public/includes/config.php.
  # Authorised via the lanlist service user's API key (acls: lanlist-services, see config.yaml).
  - title: Send queued lanlist emails
    id: lanlist-send-email
    shell: /var/www/html/lanlist-prod/scripts/run-email-send.php --job-id {{ jobId }}
    timeout: 120
    maxConcurrent: 1
    acls: [lanlist-services]
    arguments:
      - name: jobId
        title: Job ID
        type: int

  # Scheduled safety net: delivers anything left pending (failed dispatch, retries after SMTP errors).
  # Exits quietly without creating a job row when there is nothing to send.
  - title: Send queued lanlist emails (scheduled)
    id: lanlist-send-email-scheduled
    shell: /var/www/html/lanlist-prod/scripts/run-email-send.php
    timeout: 300
    maxConcurrent: 1
    execOnCron:
      - "*/5 * * * *"
```

Running the two at the same time is safe: rows are claimed atomically with a claim token, so an email is
only sent by the run that claimed it.

## Behaviour

- **Retries:** an SMTP failure puts the row back to `pending` with `next_attempt_at` set 5 minutes later. After 3
  attempts it becomes `failed`.
- **Stuck rows:** rows left in `sending` for over 15 minutes (a sender that crashed) are reclaimed. In the rare
  case that the crash came after SMTP accepted the message, the email could be sent twice.
- **Logging:** `email_log` and the `SEND_EMAIL` log entry are written when the email is actually sent, not when it
  is queued.
- **Admin page:** `listSchedulerTasks.php` ("Background jobs") shows outbox counts, recent problems, and a Retry
  link for failed emails. Each send run is an `email_send` job, linked to its OliveTin execution.

## Runtime

- PHP CLI with the same `includes/config.php`, DB and SMTP credentials as the web app.
- The action runs prod's copy of the script (`/var/www/html/lanlist-prod`). Dev and prod share the database, so
  dev's queued mail is also delivered by prod's script.
- Table: `database/mysql/17.email_outbox.sql`.
