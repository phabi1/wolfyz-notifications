# Notifications

Notifications of the Wolfzy applications:

- **in-app**: the inbox of a user of the auth server (bell of the club
  application), read with the user's access token;
- **email**: emails already rendered by the publisher (subject, HTML, text,
  attachments), **queued** and sent by a worker, with retries.

Publishers (the API) send notifications with **signed requests** (access
keys, as for the files service). Templates stay in the publishers: this
service only stores and delivers.

## HTTP API

Responses are JSON. Errors:
`{"success": false, "error": {"code": "…", "message": "…"}}`.

### Publishers (signed request)

| Request | Description |
|---------|-------------|
| `POST /notifications` | publish (body below); `201`, or `200` with `"duplicate": true` when the idempotency key was already used |
| `GET /notifications/{id}` | notification and status of its emails (notifications of the key only) |
| `DELETE /notifications?group=…` | delete the notifications of a group published by the key (`deleted`: how many, 0 when none) |
| `DELETE /notifications/{id}` | delete it: out of every inbox, emails not sent yet are cancelled (`cancelled_emails`); notifications of the key only |

```json
{
  "type": "membership.request.approved",
  "idempotency_key": "membership-request-42-approved",
  "group": "membership-request-42",
  "user": "<subject of the user on the auth server>",
  "permission": "<or: every user having this permission>",
  "title": "Adhésion validée",
  "body": "…",
  "link": "https://club.example.com/membership/requests/42",
  "data": {"request": 42},
  "email": {
    "to": "member@example.com", "to_name": "…",
    "subject": "…", "html": "…", "text": "…",
    "reply_to": {"email": "contact@example.com", "name": "…"},
    "cc": [], "bcc": [],
    "attachments": [{"filename": "facture.pdf", "content_type": "application/pdf", "content": "<base64>"}]
  }
}
```

- `type` is required (`a-z 0-9 . _ -`); `user` or `permission` (in-app),
  and/or `email`.
- `permission`: every user whose access token has it in its `permissions`
  claim sees the notification, including users given the permission later;
  each one reads and removes it on their own (`notifications_receipt`).
- With `user` or `permission`, `title` is required. `link`: http(s) URL or absolute path.
  `data`: JSON object of at most 16 KiB.
- `email`: `to`, `subject`, and `html` and/or `text`. Attachments are limited
  to `mail.max_attachments_size` bytes in all (10 MiB), and deleted once sent.
- `group` (optional, 191 characters among letters, digits, `. _ : -`): the
  notifications of a group are deleted together, e.g. those of a request once
  it is processed.
- `idempotency_key` (optional, 191 characters): the same key publishes once;
  retry a failed request with the same key without risk of duplicates.

### Users (access token of the auth server)

`Authorization: Bearer <access token>`: same tokens as the API (issuer
`security.jwt.issuer`, scope `api`). The user is the subject (`sub`) of the
token.

| Request | Description |
|---------|-------------|
| `GET /me/notifications?limit=20&before=&unread=1` | inbox, most recent first: `items`, `unread_count`, `next` (the `before` of the next page, `null` on the last) |
| `GET /me/notifications/unread-count` | `{"count": n}` |
| `POST /me/notifications/{id}/read` / `…/unread` | mark as read / unread |
| `POST /me/notifications/read-all` | mark everything as read |
| `DELETE /me/notifications/{id}` | remove from the inbox (an email still waiting is sent anyway) |

Item: `id`, `type`, `title`, `body`, `link`, `data`, `read`, `read_at`,
`created_at`. CORS: `http.cors_allowed_origins` (origin of the club app).

`GET /health` answers `{"success": true}` without authentication.

## Signature

`App\Security\Signer`, copied in the API (`App\Notification\Signer`): keep
them identical (both test suites check the same reference signature).

Headers `X-Notifications-Key` (key id), `X-Notifications-Expires` (Unix time,
at most `security.max_expires` = 15 min ahead) and `X-Notifications-Signature`:
hex HMAC-SHA256, with the secret, of

```
NOTIFICATIONS-HMAC-SHA256
<METHOD>
<path, segments rawurlencoded>
<query sorted by name, name=value rawurlencoded, joined by &>
<hex SHA-256 of the body>
<key id>
<expires>
```

Unlike the files service, the **body is signed**.

## Email queue

`bin/console mail:send` sends the emails due (50 per run). Run it **every
minute by cron** on the servers; in Docker, the `notifications-worker`
container runs it every 10 s.

- Failure (SMTP down…): new attempt after 1 min, 5 min, 30 min, 2 h, then
  every 6 h; after `mail.max_attempts` (6) attempts the email is `failed`.
- Several workers may run at once: an email is claimed before being sent. A
  worker that dies leaves its email `sending` for 10 minutes, then another one
  sends it again (it may then arrive twice).
- `bin/console mail:list --status=failed` shows the errors,
  `bin/console mail:retry <id>` queues a failed email again.

`mail.transport`: `smtp` (PHPMailer, `mail.smtp`), or `log` (written to the
PHP error log, nothing sent).

## Console

```
bin/console key:create <name> [--key-id=] [--secret=] [--if-not-exists]
bin/console key:list | key:delete <name>
bin/console mail:send [--limit=50]
bin/console mail:list [--status=] [--limit=20]
bin/console mail:retry <id>
bin/console purge [--days=90]     # older notifications and their emails
```

## Development

Docker (`../docker/docker-compose.yml`, services `notifications` and
`notifications-worker`): migrations run on start, the key of the API is
created from `NOTIFICATIONS_BOOTSTRAP_*`. Sent emails land in maildev.

Tests and PHPStan (no PHP on the host):

```
docker run --rm -v $PWD:/app -w /app --entrypoint php wolfzy-notifications vendor/bin/phpunit
docker run --rm -v $PWD:/app -w /app --entrypoint php wolfzy-notifications -d memory_limit=1G vendor/bin/phpstan analyse
```

## Production

Shared hosting, as the API: deployed by `.github/workflows/deploy.yml`
(rsync, then `bin/deploy.sh`: migrations). Set up by hand once:

1. Database, and `config/parameters.production.php` from
   `config/parameters.production.php.dist` (database, SMTP, issuer of the auth
   server, origin of the club app). The deploy never overwrites it.
2. Document root on `public/` (its `.htaccess` passes the `Authorization`
   header to PHP).
3. Key of the API: `bin/console key:create api`, then key id and secret in the
   parameters of the API (`notifications.*`).
4. Cron, every minute: `cd <dir> && APP_ENV=production php8.2-cli bin/console mail:send`;
   daily: `… bin/console purge --days=90`.
