# Liquid Leads

Outreach for Drupal 7 → 11 migration leads. Each lead is a `clients` node with
a **Lead status**. You can queue one intro email per organization. Cron sends
it as HTML with a plain-text alternative, inside a send window and under a daily cap.

## Pieces

| What | Where |
|---|---|
| Settings | `/admin/config/system/liquid-leads` (permission: *Administer leads and outreach*) |
| Leads list + bulk actions | `/admin/content/leads` (view `leads`, actions *Queue intro email*, *Mark lead unsubscribed*) |
| Unsubscribe | `/unsubscribe/{nid}/{token}`: GET shows a button, POST unsubscribes; RFC 8058 one-click POST supported |
| Suppression list | table `liquid_leads_suppression`, never purged; service `liquid_leads.suppression` → `isSuppressed($email)` |
| CSV import | Content → Leads → **Import leads** tab (paste CSV, Preview, Import), or `drush liquid-leads:import file.csv [--dry-run]`; same code (`LeadImporter`). Imported leads are status new (or researched), never ready. Sample in `sample/leads-sample.csv` |
| Tokens | `[contact:first-name]`, `[contact:name]`, `[message:unsubscribe-url]`, `[liquid_leads:mailing-address]` |

## Rules for queueing (action *Queue intro email*)

A lead is queued only if all of these hold:

- Its status is **ready**. *Researched* is not enough, because *ready* is your sign-off.
- It has a website (the template uses it).
- It has exactly one primary contact, and that contact has an email.
- For `CA-*` regions, the primary contact has a consent basis.
- The address is not suppressed.
- No intro has been sent or queued for it yet.
- A template exists: `lead_intro_{campaign}` if a campaign is set, else `lead_intro_d{version}`.
- The mailing address setting is filled in.

New `lead_intro_*` message templates need the same five fields as
`lead_intro_d7` (field_lead, field_recipient_email, field_delivery_state,
field_sent_time, field_mail_message_id). Partial 0 is the subject and partial 1 is the HTML body.

### Auto-queue (off by default)

With **Queue ready leads automatically** on, each cron run queues every lead
with status *ready* that passes the checks above, so setting a lead to *ready*
becomes the only review. Leads that fail a check are skipped and logged.

## Lead status flow

*ready* → (Queue intro email) → **queued** → (cron sends) → *sent*.
If a send fails or is refused, the message is marked failed, the lead goes back to *ready*,
and the reason is appended to the lead's notes. Deleting a queued message also puts
the lead back to *ready*. An unsubscribe always wins: the lead becomes *unsubscribed*
and its queued message is cancelled.

## Sending

`hook_cron()` sends queued messages oldest first. It sends only on the send days and inside the
window (America/Toronto), never more than *Maximum per cron run* at a time
(default 1), and never past the daily cap (default 5). Just before sending, it checks
suppression, the lead status and "one per organization" again. If a message is refused or
the SMTP transport fails, the message is set to *failed* and the reason is logged (channel `liquid_leads`).

Headers: From, Reply-To, Bcc, Message-ID, List-Unsubscribe (https + mailto),
List-Unsubscribe-Post. There is no tracking pixel and no click tracking.

### Mail plugin

The module adds no contrib module and makes no composer changes. Core's experimental `symfony_mailer` plugin
already uses symfony/mailer, but it sends plain text only. `LeadsHtmlMailer` extends it to
send `multipart/alternative` (HTML + text). It applies **only** to mail sent by
this module. A config override sets `system.mail:interface.liquid_leads`, so contact
forms, password resets and other site mail are not affected, and a config import cannot
remove the override.

## SMTP transport (settings.php: no credentials in config)

Add the DSN to `web/sites/default/settings.php` on the live site, or to a
settings.local.php that settings.php includes. URL-encode the password if it
has special characters. Use a Zoho **app-specific password** if 2FA is on.

```php
// Lead outreach SMTP (Zoho). SSL on 465:
$settings['liquid_leads_mailer_dsn'] = 'smtps://peter%40migrations.liquidcms.ca:APP_PASSWORD@smtppro.zoho.com:465';
// or STARTTLS on 587:
// $settings['liquid_leads_mailer_dsn'] = 'smtp://peter%40migrations.liquidcms.ca:APP_PASSWORD@smtppro.zoho.com:587';
```

Zoho's host depends on the account: `smtppro.zoho.com` for domain (organization)
mailboxes, `smtp.zoho.com` for personal ones, and a regional variant
(for example `smtppro.zohocloud.ca`) if the account is in another data center.
Use the host shown in Zoho Mail → Settings → Mail Accounts → SMTP.

The DSN is read in this order: `$settings['liquid_leads_mailer_dsn']`, then the
`LIQUID_LEADS_MAILER_DSN` environment variable. On DDEV only, it falls back to
Mailpit (`smtp://127.0.0.1:1025`). Without a DSN anywhere else, nothing is sent, the
messages stay queued, and an error is logged. The status report shows whether
a DSN is set.

The **From address** must be the Zoho mailbox itself. Zoho rejects other senders.

## Cron

Run cron at least hourly on weekdays during the window, for example with a system crontab:

```
*/30 * * * 1-5 cd /path/to/site && vendor/bin/drush --uri=https://www.liquidcms.ca cron
```

Links in the email (unsubscribe, logo) use the **Public base URL** setting,
because a cron run has no browser request to take the host from.

## Suppression list

Content → Leads → **Suppression list** (`/admin/content/leads/suppressed`) shows
every address and whole-domain entry that is never emailed, how it was added and
the lead it came from. You can add an address or a domain by hand, and remove
entries (removing does not change any lead's status).

Drush: `drush llsup [search]` lists entries; `drush llsup-remove <email|domain>`
removes one. Queue helpers: `drush llq [--all]` and `drush llq-clear [--lead=N] [-y]`.

## CC on intro

Each contact has a **CC on intro** checkbox (CSV column `cc`: y/n). The intro goes
**To** the primary contact, with up to 3 ticked contacts on **Cc**. A ticked contact
is left out, with a dated line in the lead's notes, if it has no or an invalid
email, is the primary itself, is suppressed, or is on a Canadian (CA-*) lead
without a consent basis. The lead is never refused because of a CC. CCs
suppressed after queueing are dropped at send time. The Message keeps the
addresses actually copied (`field_cc_emails`). The Leads list shows
"CC: names" under the primary contact.

**Unsubscribe with CCs:** everyone on a shared email gets the same unsubscribe
link, so we can't tell who clicked. An unsubscribe (link or one-click) from any
recipient therefore suppresses **all** recipients of that intro and sets the
lead to Unsubscribed. The confirmation page lists the other addresses that
will also be stopped.

## On / off switches

Lead outreach settings → **On / off**:

- **Sending enabled** is the master switch for the cron sender, and it is off by default. While it is off, nothing is sent, but you can still review and queue leads. Queued intros wait until you switch it on, then go out within the window, days and caps. `drush llq` and the status report show when sending is disabled.
- **Automatic queueing** (`auto_queue`), when on, makes cron queue every Ready lead that passes the checks. It is independent of sending.

Lead gathering runs outside Drupal (scripts and CSV import), so it has no switch here.

## Lead gathering API

The lead-gathering script (`scripts/leadgen/push_leads.py`) sends leads over HTTPS:

- `GET /api/leads/status` returns `gathering_enabled`, `sending_enabled`, the existing lead websites (`known_sites`) and the suppressed addresses and domains.
- `POST /api/leads/import[?dry_run=1]` takes the same CSV as the Import leads tab, either as a `text/csv` body or as JSON (`{"csv": "...", "dry_run": true}` or `{"rows": [{...}]}`). It runs `LeadImporter`, so leads are created as new or researched only.

Every request needs the header `X-Leads-Key`, which must match `$settings['liquid_leads_api_key']` in settings.local.php (or the env var `LIQUID_LEADS_API_KEY`).

- A missing or wrong key gets a 403. After 10 bad attempts in an hour from one IP, that IP gets a 429.
- When **Lead gathering enabled** is off, import returns 409.
- Limits: 2 MB and 2,000 rows per request, and 60 imports per hour.
