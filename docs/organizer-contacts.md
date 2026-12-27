# Organizer contacts and "claim your listing" invitations

Crawlers, moderators and organizers can add contact details to organizers, including organizers with no
site users: email addresses, phone numbers and contact pages, each with the page it was found on. They are
never shown publicly. The code is in `public/includes/functionality/organizer_contacts.php`.

## Who can do what

| Who | Can |
|---|---|
| `ADD_ORGANIZER_CONTACTS` (for crawler service accounts) | See any organizer's contacts, and add them. Must give `sourceUrl`. Their contacts wait for approval |
| Members of the organizer | See its contacts, and add them (approved straight away) |
| `MODERATOR` | All of the above (approved straight away), and approve, reject, or reject and block |

Service accounts are never trusted to approve, whatever their permissions or organizer membership:
their contacts always wait for review, and they get 403 on approve (they may still reject and block).

The permission is new (migration 32). To set up a crawler, create a service account and grant it
`ADD_ORGANIZER_CONTACTS` only. It needs no edit or publish rights.

Moderators review contacts at **System → Organizer contacts** (`/moderation/contacts`, with the pending
count in the menu), or on the organizer's page, which also has a form to add one. The API is in
[service-accounts.md](service-accounts.md#organizer-contacts).

## Approving

Approve an email address only when it is plainly the organizer's: a group or event address, or one it
publishes for contact. Use **Reject and block** for a person's private address that shouldn't have been
collected: the address goes in `email_suppressions` and is never emailed.

Only a person (a human moderator) can approve. A contact marked approved with no reviewer, or approved
by a service account, shows as **Needs review** and is never invited.

## The invitation

`scripts/run-contact-invites.php` emails approved contact addresses once, inviting the organizer to claim
its listing. It considers addresses of organizers that are:

- publicly listed (published, not excluded from moderation);
- not marked stale;
- without site users (nobody has `users.organization` set to it).

It skips addresses that:

- unsubscribed, or were blocked;
- were already invited for that organizer (one invitation per address and organizer, ever);
- got any contact email in the last 30 days (an address listed on several organizers);
- belong to a site account (that person can just ask to join).

At most 20 invitations go out per run, so a backlog goes out over several days.

Each email:

- says where the address was found (`sourceUrl`; "through our volunteer moderators" without one), why we're
  writing, and that it is the only email;
- links to `/claim?t=…`. Once logged in, that sends a join request, noting the invited address (and whether
  the account has the same address) for the moderator approving it in Join requests;
- has an unsubscribe link (`/unsubscribe?t=…`, which asks before unsubscribing, because mail scanners open
  links) and `List-Unsubscribe` / `List-Unsubscribe-Post` headers for one-click unsubscribing in mail apps
  (RFC 8058);
- is recorded in `organizer_contact_emails` before it is sent, so a failure can't send it twice. Only a
  hash of the link token is stored.

These requirements come from UK and EU rules on emailing an address that wasn't given to us. The privacy
policy has a section on organizer contacts.

## Config (`public/includes/config.php`)

```php
define('CONTACT_INVITES', true); // unset or false = every run is a dry run
```

Without it, the script only prints who it would email. A dry run sends nothing and writes nothing:

```sh
php scripts/run-contact-invites.php --dry-run
```

The organizer emails that were already on the site (copied in by migration 32) have no reviewer, so they
are in the review queue and are not invited until a moderator approves them. Check the dry run first.

## OliveTin actions (add to `30-lanlist-actions.yaml` in the GitOps repo)

```yaml
  # Scheduled: "claim your listing" invitations to approved organizer contacts.
  # Sends only when CONTACT_INVITES is true in config.php.
  - title: Send lanlist contact invitations
    id: lanlist-contact-invites
    shell: /var/www/html/lanlist-prod/scripts/run-contact-invites.php
    timeout: 900
    maxConcurrent: 1
    execOnCron:
      - "30 10 * * *"

  # Manual: print who the invitation job would email now, sending and recording nothing.
  - title: Preview lanlist contact invitations (dry run)
    id: lanlist-contact-invites-dry-run
    shell: /var/www/html/lanlist-prod/scripts/run-contact-invites.php --dry-run
    timeout: 300
    maxConcurrent: 1
```

## Tables (migration 32)

| Table | What |
|---|---|
| `organizer_contacts` | The contacts: organizer, kind, value (emails in lower case), label, sourceUrl, note, status (pending, approved, rejected), who added and reviewed it |
| `organizer_contact_emails` | Each email sent to a contact: kind, token hash, when sent, when claimed |
| `email_suppressions` | Addresses never to email with contact emails: reason (unsubscribed, moderator) |
| `email_outbox.headers` | Extra headers for queued emails (the unsubscribe headers) |
