# honkio/honkio-php

The official PHP SDK for [HonkIO](https://honkio.ca): Canadian SMS and email, with CASL built in. Data is stored in Canada.

- PHP 8.2 or newer, [Guzzle](https://docs.guzzlephp.org) 7 (any `GuzzleHttp\ClientInterface` can be injected)
- Requests are associative arrays in the API's own snake_case; responses are decoded associative arrays
- Errors are exceptions, and every one of them implements `Honkio\Exception\HonkioException`
- Retries what waiting fixes (a number's per-minute sending rate, the carrier asking to slow down), with an idempotency key so a retried send never goes out twice
- Live sending and live receiving (buying a number, the managed inbound email address, a domain's receiving toggle) need the account owner's phone verified once; test keys skip it

On Laravel? Use [`honkio/laravel`](https://honkio.ca/docs/sdk) for a mail transport, an SMS notification channel and HonkIO Auth sign-in (a Socialite provider, a guard and middleware).

## Install

```sh
composer require honkio/honkio-php
```

## Quickstart

Create a key in the dashboard under API Keys, Create key (<https://honkio.ca/dashboard/keys>); the full key is shown once, right after you create it. Start with a test key (`mk_test_...`): nothing is delivered or charged.

### Send an SMS

```php
<?php

use Honkio\Exception\ApiException;
use Honkio\Honkio;

$honkio = new Honkio(getenv('HONKIO_API_KEY'));

try {
    $message = $honkio->messages->send([
        'from' => '+1416XXXXXXX', // one of your HonkIO numbers
        'to' => '+1613XXXXXXX',   // a Canadian number you hold consent for
        'body' => 'Hello from HonkIO!',
    ], idempotencyKey: 'order-1042');

    echo $message['id'], ' ', $message['status'], "\n";
} catch (ApiException $e) {
    echo $e->errorCode, ': ', $e->getMessage(), "\n"; // e.g. NO_CONSENT
}
```

`new Honkio()` with no argument reads `HONKIO_API_KEY`, and throws `InvalidArgumentException` if neither is set. Options: `new Honkio($key, ['base_url' => ..., 'timeout' => 30, 'http_client' => $guzzle, 'max_retries' => 2, 'max_retry_delay' => 60])`; see [Retries](#retries).

### Send an email

```php
$email = $honkio->emails->send([
    'from' => 'Acme <onboarding@test.honkio.ca>',
    'to' => 'delivered@test.honkio.ca',
    'subject' => 'Hello from HonkIO',
    'html' => '<p>It works.</p>',
]);
```

Email is transactional by default. Marketing email must set `'is_commercial' => true`: it needs CASL consent on file for the recipient, goes to exactly one recipient, and carries an unsubscribe footer. Transactional email also reaches addresses that unsubscribed, so a promotion sent without the flag would get around the unsubscribe.

## Errors

Every exception implements `Honkio\Exception\HonkioException`, so `catch (HonkioException $e)` catches them all.

| Exception | When |
|---|---|
| `ApiException` and its subclasses | The API refused the request. `$e->errorCode` is the API's code (`NO_CONSENT`), `$e->statusCode` the HTTP status (also `getCode()`), `$e->getMessage()` its message, `$e->details` its details |
| `ConnectionException` | No response arrived (DNS, refused connection, timeout). The send may or may not have happened |
| `InvalidArgumentException` | A caller mistake caught before anything was sent: no API key, an empty or `.` or `..` id, a consent call naming both or neither subject, a missing webhook secret |
| `SignatureVerificationException` | A webhook could not be verified; see [Webhooks](#webhooks) |

`ApiException` subclasses by status: `BadRequestException` (400), `AuthenticationException` (401), `PaymentRequiredException` (402), `PermissionDeniedException` (403), `NotFoundException` (404), `ConflictException` (409), `UnprocessableEntityException` (422), `RateLimitException` (429), `UnavailableForLegalReasonsException` (451), `InternalServerException` (5xx). A response whose body is not JSON (a proxy error page, say) has `errorCode` `application_error`.

`details` is the API's `details` when it sent one (validation paths, `retry_after`, missing template keys, `['attempts_remaining' => 4]` on `VERIFICATION_INVALID_CODE`). Otherwise it holds whatever the API sent beside the error envelope.

```php
try {
    $honkio->verify->check($id, ['code' => '123456']);
} catch (Honkio\Exception\ApiException $e) {
    if ($e->errorCode === 'VERIFICATION_INVALID_CODE') {
        echo $e->details['attempts_remaining'];
    }
}
```

The general codes and every SMS and email code are listed at <https://honkio.ca/docs/errors>.

## Retries

The client sends a call again when the API refused it only because it should wait:

| `errorCode` | Retried |
|---|---|
| `NUMBER_RATE_LIMITED` (429) | always: the sending number already has a minute of message segments waiting at the carrier (a local number sends 10 segments a minute) |
| `CARRIER_THROTTLED` (503) | always: the carrier asked HonkIO to slow down and did not take the message; nothing was charged |
| `CARRIER_UNAVAILABLE` (503) | always: the carrier could not be reached; nothing was sent or charged |
| `ATTACHMENT_SCAN_UNAVAILABLE` (503) | always: the malware check on an email's or a secure message's files, or a text's pictures, could not run; nothing was sent or charged (`Retry-After` is 60 seconds) |
| `RATE_LIMITED` (429) | on a GET or a send with an idempotency key. Elsewhere it can be the route's own limit, such as one verification start per recipient a minute, where a repeat would send again |
| `ConnectionException` | on a GET or a send with an idempotency key: the request may have reached the API |
| `EMAIL_IDEMPOTENCY_IN_PROGRESS`, `PUSH_IDEMPOTENCY_IN_PROGRESS` (409) | always, with the same key: your first attempt is still being processed, and the repeat returns its result |
| `application_error` with 502, 503 or 504 | on a GET or a send with an idempotency key: a gateway answered in place of the API, which may have had the request |

Each retry waits as long as the API's `Retry-After` header (seconds, or an HTTP date to wait until) or `details['retry_after_seconds']` says, or backs off exponentially with jitter when it says nothing. By default a call is retried at most 2 times, and a wait longer than 60 seconds is not waited out: the exception is thrown at once. When retrying does not help, the last exception is thrown, the same as without retries. The client waits with `usleep()`, so a retry blocks the PHP process for the wait.

```php
$honkio = new Honkio($key, ['max_retries' => 4, 'max_retry_delay' => 30]);
$noRetries = new Honkio($key, ['max_retries' => 0]);
```

When a send fails in a way that leaves its outcome unknown (no answer, a 409 or a 5xx), the exception's `$idempotencyKey` holds the key it carried, yours or the one the client made. Pass it as `idempotencyKey` when you try the same send again, so it can't go out or be charged twice.

Never retried: `CARRIER_TIMEOUT` (the message may have gone out: check its status with `messages->get()` before sending again), `DAILY_LIMIT_REACHED`, `FANOUT_LIMIT_REACHED`, `RECIPIENT_RATE_LIMITED`, `SENDING_PAUSED`, `NUMBER_QUEUE_FULL`, `SCHEDULED_LIMIT_REACHED`, the file refusals (`ATTACHMENT_MALWARE_DETECTED`, `EMAIL_ATTACHMENT_TYPE_BLOCKED`, `EMAIL_ATTACHMENT_NOT_SCANNABLE`, `SECURE_MESSAGE_FILE_TYPE_REFUSED`, `PICTURE_REFUSED`), and every validation, consent or authentication error.

A local number sends 10 message segments a minute, so a burst bigger than that is spread out at that pace: each refusal says how long until there is room (about 6 seconds per segment waiting). For a list, send to a contact group or pace your sends; for real volume, use a verified toll-free number. Do not spread one list across several numbers to go faster: carriers treat that as snowshoeing and it breaks the acceptable use policy.

### Send limit and number queues

`messages->send()` returns the message with `estimated_send_at`: an ISO 8601 estimate of when the carrier should start sending it, from the segments already waiting on the sending number (`null` in test mode and on a retry that returned an earlier send). `sendLimit->get()` shows the rest before a burst: the daily cap and what is left of it, the per-recipient caps, probation, any pause, past volume requests, and `number_queues`, each number's carrier queue.

```php
$limits = $honkio->sendLimit->get();
echo $limits['remaining'], ' of ', $limits['daily_limit'], " left today\n";
foreach ($limits['number_queues'] as $queue) {
    // parts_per_minute is 10 for a local number; clears_at is null when nothing is waiting.
    echo $queue['phone_number'], ' ', $queue['queued_parts'], ' ', $queue['parts_per_minute'], ' ', $queue['clears_at'] ?? '-', "\n";
}
```

## Idempotency

`messages->send`, `emails->send`, `batch->send`, `secureMessages->send` and `schedules->create` always send an `Idempotency-Key` header: the key you pass as their last argument, otherwise a generated UUID that stays the same on each retry of that call. The API answers a repeated key with the original result, so a retry can never send or charge twice.

The generated key covers only the client's own retries. If your code sends again after an exception (a queued job that runs again, say), pass your own key, derived from what is being sent (an order id), so the API recognises the repeat.

```php
$honkio->emails->send($params, idempotencyKey: 'welcome-user-42');
```

## Request shapes

Parameters are arrays with the API's snake_case keys (`scheduled_at`, `is_commercial`, `reply_to`). A key you leave out is not sent; a key set to `null` is sent as JSON null, which clears a nullable field (`$honkio->templates->update('welcome', ['from_address' => null])`). In query parameters `null` means "not given" and is left out. A `DateTimeInterface` is converted to UTC and sent as ISO 8601 with a `Z` suffix (`2026-10-14T16:30:00.000Z`). The fields the API declares as plain dates (`date_from` and `date_to` on `messages->list`, `last_transaction_date` on `consents->create`) take a `YYYY-MM-DD` string; a `DateTimeInterface` passed there is sent as its UTC date.

An empty array for an object-typed field is sent as `[]`, not `{}`; pass `new \stdClass()` for an empty object. The one exception is `emails->send` and `batch->send`, where an empty `variables` or `headers` map is always sent as `{}`. (On `templates`, `emailTemplates` and `emails->received->simulate` the same keys are lists, and stay lists.)

Query lists repeat the key (`['status' => ['a', 'b']]` becomes `status=a&status=b`). Ids and other path values are separate string arguments: `$honkio->webhooks->update($id, ['active' => false])`. Deletes return `null`.

## Resources

| Property | Methods |
|---|---|
| `messages` (SMS) | `send($params, $idempotencyKey)` (the message plus `estimated_send_at`; `scheduled_at` sends it later, `expires_at` is the latest it may go out, by default `scheduled_at` plus 24 hours, else it fails with `SCHEDULED_SEND_EXPIRED` and is refunded), `get($id)`, `list($query)`, `update($id, $params)` (reschedule; `expires_at` null resets the deadline), `cancel($id)` (a scheduled message, refunded), `picture($id, $position)` (the picture as a string of bytes) |
| `pictureMessages` | `get()`, `update(['enabled' => $on])`, `updateNumber($id, ['enabled' => $on])`; see [Picture messages](#picture-messages) |
| `phoneNumbers` | `areaCodes()`, `search($query)` (`area_codes` may be a list), `provision($params)` (live keys; charges your balance), `list()`, `get($id)`, `release($id)` |
| `tollFreeVerifications` | `options()`, `create($params)`, `update($id, $params)`, `submit($id)`, `cancel($id)`, `get($id)`, `list($query)` |
| `businessVerification` | `get()` (null before a profile is saved), `save($params)`, `submit()` |
| `autoTopup` | `get()`: settings, saved card summary, pause state. Read-only |
| `monthlyBilling` | `get()`: `billing_mode`, `status` (`off`, `awaiting_card`, `active`, `retrying`, `held`), `credit_limit_cents`, `amount_owed_cents`, the saved card, `next_charge_at`, `pay_now` and the 6 most recent charges. Read-only |
| `sendLimit` | `get()`: the daily cap and usage, per-recipient caps, probation, any pause, past volume requests, and `number_queues`; see [Send limit and number queues](#send-limit-and-number-queues) |
| `pricing` | `get()`: current prices in CAD cents (`message_cost_cents`, `verification_cost_cents`, number rent and fees; email and push in millicents) |
| `topupCapRequests` | `create($params)`, `list()` |
| `optInConfirmations` | `send($params)`, `list($query)` |
| `codes` | `send($params)` (`to`, `body`): a sign-in code you were given, from your local numbers. No consent record; the body is never stored. Needs the Sign-in codes key product. A body that is not only a code (4 to 10 digits, no link, at most 2 segments) throws with code `CODE_MESSAGE_INVALID` and `details['reason']`. Never retried |
| `verify` | `start($params)`, `check($id, $params)`, `get($id)`, `list($query)`. A test key sends nothing; the verification's `test_code` is the code that completes it (`null` on a live one) |
| `consents` | `create($params)`, `recordBatch($params)`, `list($query)`, `check($subject)`, `revoke($subject)` |
| `consentBatches` | `list($query)`, `get($id)` |
| `webhooks` | `create`, `list`, `get`, `update`, `remove`, `deliveries($id, $query)`, `deadLetters($id, $query)`, `replay($deadLetterId)`, `discard($deadLetterId)`, `reactivate($id)`, `rotateSecret($id)`, `sendTest($id)`, `verify($rawBody, $headers, $secret)` |
| `emails` | `send($params, $idempotencyKey)`, `get($id)`, `list($query)`, `update($id, $params)`, `cancel($id)` |
| `emails->received` | `list($query)`, `address()`, `setAddressEnabled($enabled)`, `get($id, $query)`, `raw($id)`, `attachment($id, $attachmentId)` (both return the body as a string), `simulate($params)` (test keys only) |
| `batch` | `send($emails, $idempotencyKey)`: a list of up to 100 emails, or `['template' => ..., 'recipients' => [...]]` for up to 500 recipients |
| `domains` | `create($params)`, `get($id)`, `list()`, `update($id, $params)`, `verify($id)`, `remove($id)` |
| `suppressions` | `create(['email_address' => ...])`, `list($query)` (`reason`, `address`), `remove($emailAddress)` |
| `schedules` | `create($params, $idempotencyKey)`, `preview($params)`, `list($query)` (`status`, `target_type`, `limit`, `cursor`), `get($id)`, `update($id, $params)`, `pause($id)`, `resume($id)`, `skip($id)`, `delete($id)`, `runs($id, $query)`; see [Schedules](#schedules) |
| `secureMessages` | `send($params, $idempotencyKey)`, `list($query)` (`status`, `channel`, `limit`, `cursor`), `get($id)`, `content($id)` (needs the `secure_message_content` permission), `resend($id)`, `revoke($id)`; see [Secure SMS](#secure-sms) |
| `templates` | Templates with email, SMS and push parts in English and French (`/v1/templates`): `create`, `get($idOrAlias)`, `list`, `update`, `publish`, `rollback($idOrAlias, ['version' => 2])`, `versions`, `remove`; see [Templates](#templates) |
| `emailTemplates` | Deprecated: use `templates`. The email-only shape (`/v1/email-templates`) of the templates that have an email part, with the same methods |
| `authApps` | HonkIO Auth; see [HonkIO Auth](#honkio-auth) |

`Honkio\Endpoints::ALL` lists every route the SDK calls as `[resource, method, HTTP method, path]`, except the HonkIO Auth export download link, which is in `Honkio\Endpoints::UNCHECKED`.

### Templates

A template holds a part for each channel you send it on (`email`, `sms`, `push`), in English, French or both. `templates` makes and edits any template, including an SMS-only or French one. `emailTemplates` (deprecated) keeps the older email-only shape for templates with an email part.

```php
$honkio->templates->create([
    'name' => 'Sign-in code',
    'alias' => 'signin-code',
    'default_language' => 'en',
    'variables' => [['key' => 'code']],
    'parts' => [
        'en' => ['sms' => ['text' => 'Your Acme code: {{ code }}']],
        'fr' => ['sms' => ['text' => 'Votre code Acme : {{ code }}']],
    ],
]);
$honkio->templates->publish('signin-code'); // live keys only; a test key sends the draft

$honkio->messages->send(['from' => '+1416XXXXXXX', 'to' => '+1613XXXXXXX', 'template' => 'signin-code', 'variables' => ['code' => '123456'], 'language' => 'fr']);
```

A send in a language uses that language's part for the channel, else the default language's. On `update`, each part you name replaces that part, `null` removes it, and parts you leave out are kept; `'parts' => ['fr' => null]` removes every French part. `publish`, `rollback` and `remove` need a live key.

### Schedules

A schedule stores one send and a rule for when it repeats, in a time zone: an appointment reminder every Monday, a digest on the first of the month. Each run is an ordinary send, checked and charged when it goes out. `rule` is a 5-field `cron` or an `nth_weekday` (`['weekday' => 'fri', 'nth' => -1, 'time' => '16:00']` is the last Friday); `target` holds one of `sms`, `email`, `push`, `notify` or `group_sms` with that endpoint's body.

```php
$schedule = $honkio->schedules->create([
    'name' => 'Monday appointment reminders',
    'rule' => ['cron' => '0 9 * * 1'], // Mondays at 09:00
    'timezone' => 'America/Toronto',
    'target' => ['sms' => ['from' => '+1416XXXXXXX', 'to' => '+1613XXXXXXX', 'body' => 'Reminder: your appointment is this week.']],
], idempotencyKey: 'reminders-patient-42'); // a retried create returns this schedule, never a second one

$page = $honkio->schedules->list(['status' => 'active', 'limit' => 20]); // $page['data'], $page['has_more'], $page['next_cursor']
$honkio->schedules->pause($schedule['id']);
$honkio->schedules->resume($schedule['id']); // from the next occurrence after now; missed runs are not sent
```

`create` always sends an `Idempotency-Key`: yours, or a generated one kept across retries. `preview(['rule' => ..., 'timezone' => ...])` returns the next five run times without creating anything. A key limited to some numbers or domains must name a `from` it may use, and sees only its own schedules, so a `list` page can come back short while `has_more` is true.

### Secure SMS

The resource is `secureMessages`, and each item it sends is a secure message. A secure message sends text and files to one recipient without putting them in a text or an email. HonkIO stores the content encrypted at rest in Canada. The recipient gets a short notice with a link, by text or by email, opens the link and enters a one-time code to read the message on a HonkIO page; the notice carries none of the content. `to` is one Canadian mobile number (a notice by text) or one email address (a notice by email); `from` is one of your numbers or an address on a verified domain. An optional `secret` adds a question the recipient answers after the code.

```php
$message = $honkio->secureMessages->send([
    'to' => '+16045559876', // or an email address, for a notice by email
    'from' => '+14165551234',
    'body' => 'Your March statement is attached.',
    'attachments' => [['filename' => 'statement-2027-03.pdf', 'content_base64' => 'JVBERi0xLjQ=', 'content_type' => 'application/pdf']],
    'reference' => 'Statement 1042', // shown in the notice, never content
    'secret' => ['prompt' => 'Your date of birth, YYYY-MM-DD', 'answer' => '1980-01-02'],
    'expires_in' => 7 * 24 * 60 * 60, // seconds; the longest is 30 days
], idempotencyKey: 'statement-1042'); // a retried send returns this message, never a second one

$current = $honkio->secureMessages->get($message['id']); // status, counters, times; never the content
$honkio->secureMessages->resend($message['id']); // a new link and a fresh notice; the old link stops working
$honkio->secureMessages->revoke($message['id']); // the link stops and the content is deleted at once
```

`send` always sends an `Idempotency-Key`: yours, or a generated one kept across retries. `get` and `list` return status, counters and times, never the content, the file names or the link. `content($id)` reads back what you sent while it is stored, and needs the separate `secure_message_content` permission: a key has it only if it was created with it, and an agent (OAuth) connection never does. A live send is charged a flat price and each `resend` a lower one (`pricing->get()`), at most 5 resends for each message; `resend` is never retried automatically, since each attempt is a paid resend. A notice by text needs CASL consent on file, like any text. With a test key nothing is sent or charged, and the answer carries `link` and `test_code` so you can walk the recipient page.

Every file is checked for malware before anything is stored, sent or charged. A file that matches known malware throws with code `ATTACHMENT_MALWARE_DETECTED` (`details['filename']`, `details['signature']`). Programs and scripts, Office files with macros, password-protected files and archives, web pages and SVG images, and archives too large or too deeply nested to check are refused whatever they are called, with `SECURE_MESSAGE_FILE_TYPE_REFUSED` (`details['filename']`, `details['reason']`: `executable`, `macros`, `encrypted`, `web_page`, `type` or `too_complex`); send a PDF or an image instead. Email attachments get the same malware check (see [Retries](#retries) for `ATTACHMENT_SCAN_UNAVAILABLE`).

### Picture messages

A picture message (MMS) carries 1 to 5 JPEG, PNG or GIF pictures, up to 10 MB each and 20 MB together, with `body` as an optional caption. HonkIO shrinks them to fit the 600 KB carriers accept, except a GIF, which must fit as it is. `content` is the file in base64.

Picture messages are off until you turn them on, for the account and then for each number. Each switch turns sending and receiving pictures on together.

```php
$honkio->pictureMessages->update(['enabled' => true]); // the account; needs a live key
$honkio->pictureMessages->updateNumber('pn_123', ['enabled' => true]); // one number, by its id

$message = $honkio->messages->send([
    'from' => '+14165551234',
    'to' => '+16045559876',
    'body' => 'Your order is ready.', // optional
    'pictures' => [['content' => base64_encode(file_get_contents('order.jpg'))]],
], idempotencyKey: 'order-1042');

file_put_contents('copy.jpg', $honkio->messages->picture($message['id'], 0));
```

A picture message costs one flat price to send and one to receive, however many pictures or long the caption (`picture_message_price_cents` and `picture_message_inbound_price_cents` in `pricing->get()`). It needs CASL consent, and works with a scheduled time, a template and an idempotency key like any text. A [recurring schedule](#schedules)'s `sms` or `group_sms` target takes `pictures` too: they are checked and shrunk when you save it, `schedules->get()` returns them in base64 and `schedules->list()` leaves them out. A group run costs the flat price for each member. A refusal throws with its code: `PICTURE_MESSAGES_OFF` (403) when a switch is off, `PICTURE_REFUSED` (422, `details['reason']`) when the pictures cannot be sent, and `ATTACHMENT_MALWARE_DETECTED` (422). Nothing is sent or charged for any of them.

A `message.received` event for a picture message has `media_count`, how many files the sender included, and `pictures`, the ones that were kept, in the same shape as on the message. Download each with `messages->picture($id, $position)`; a picture is deleted when its message text is, and is then `NOT_FOUND`.

### Consent

`check` and `revoke` take exactly one of `phone_number` or `email_address`; anything else throws `InvalidArgumentException` before a request is sent.

```php
$honkio->consents->create(['phone_number' => '+1613XXXXXXX', 'consent_type' => 'express', 'source_description' => 'Booking form']);
$honkio->consents->check(['phone_number' => '+1613XXXXXXX']);
$honkio->consents->revoke(['email_address' => 'ada@example.ca']); // returns null
```

### Receiving email

```php
$address = $honkio->emails->received->address();
$page = $honkio->emails->received->list(['limit' => 10]);
$mime = $honkio->emails->received->raw($page['data'][0]['id']); // string
```

## Webhooks

Check every delivery before you act on it. Pass the raw request body exactly as received, before any JSON parsing, and the headers.

```php
use Honkio\Exception\SignatureVerificationException;
use Honkio\Webhook;

$rawBody = file_get_contents('php://input');

try {
    $event = Webhook::verify($rawBody, getallheaders(), getenv('HONKIO_WEBHOOK_SECRET'));
} catch (SignatureVerificationException $e) {
    http_response_code(400);
    exit;
}

if ($event['type'] === 'message.delivered') {
    // ...
}
```

The signature is HMAC-SHA256, keyed with the signing secret as UTF-8 (not hex-decoded), over `"{X-HonkIO-Timestamp}.{raw body}"`. A timestamp more than 300 seconds from now is refused as a possible replay; pass a fourth argument to change that. Header names are matched case-insensitively and a value may be a string or a list of strings, so PSR-7 and Laravel header arrays work as they are. A missing secret throws `InvalidArgumentException`; anything about the headers, signature, timestamp or body throws `SignatureVerificationException`. `Honkio\WebhookEvents::ALL` lists every event a webhook can subscribe to. See <https://honkio.ca/docs/webhooks/signing> for the published test vector.

## HonkIO Auth

HonkIO Auth is hosted, passwordless sign-in (email code or link, text code, passkeys) on a hostname you own, with users stored in Canada. The management API needs a key with the `auth_apps`, `auth_users` or `auth_organizations` permission; the full reference is at [honkio.ca/docs/auth/api](https://honkio.ca/docs/auth/api).

### Managing apps

`$honkio->authApps` manages apps, their users and settings. It needs a key with the `auth_apps` permission (`auth_users` for users, sessions, sign-in history and exports; `auth_organizations` for organizations and invitations).

```php
$app = $honkio->authApps->create([
    'hostname' => 'login.example.ca',
    'name' => 'Acme',
    'redirect_uris' => ['https://app.example.ca/auth/callback'],
]);
// Publish $app['dns_records'] (a TXT and a CNAME), then:
$honkio->authApps->verifyDomain($app['id']);
// $app['client_secret'] is shown once.

$honkio->authApps->uploadLogo($app['id'], file_get_contents('logo.png'), 'image/png');
$honkio->authApps->users->block($app['id'], 'usr_...', reason: 'spam');
$honkio->authApps->organizations->create($app['id'], ['name' => 'Team']);

// Move the app to another hostname you own: publish the new records, then verifyDomain() again.
$moving = $honkio->authApps->update($app['id'], ['hostname' => 'auth.example.ca']);
// $moving['hostname_change'] says what the switch does to passkeys; changed your mind?
$honkio->authApps->cancelHostnameChange($app['id']);
```

| Property | Methods |
|---|---|
| `authApps` | `create`, `list($query)`, `get`, `update` (a `hostname` sent on its own moves the app to a new hostname once it is proven), `cancelHostnameChange`, `remove`, `rotateSecret`, `verifyDomain`, `uploadLogo($id, $bytes, $contentType)` (sent as multipart/form-data), `removeLogo`, `signIns($id, $query)`, `signInPolicy`, `updateSignInPolicy` |
| `authApps->security` | `get`, `update`, `summary($id, $window)`, `blocklist`, `addToBlocklist`, `removeFromBlocklist($id, $entryId)` |
| `authApps->plan` | `get`, `change($id, $plan, $dryRun)`, `cancelScheduledChange`, `costs($id, $month)`, `usage` |
| `authApps->organizations` | `list`, `create`, `get`, `update`, `remove`, `memberships`, `addMembership`, `membership($id, $orgId, $userId)`, `updateMembership`, `removeMembership`, `roles`, `putRole($id, $orgId, $name, $params)` (creates or updates; `createRole` and `updateRole` call it), `removeRole` |
| `authApps->invitations` | `list`, `create`, `get`, `revoke` |
| `authApps->users` | `list`, `get`, `update`, `block($id, $userId, $blocked, $reason)`, `unblock`, `remove`, `removeLikelyBots($id, $createdBefore, $stepUpToken)` (an `auth_users:bulk_delete` step-up per call; a batch at a time, repeat while `more`), `sessions`, `signIns($id, $userId)`, `passkeys($id, $userId)` (public metadata; `usable` is false for one made under a passkey scope the app no longer uses), `removePasskey($id, $userId, $passkeyId)` (tells the user, ends their sessions; needs `auth_users` with delete), `revokeSession($id, $sessionId)` |
| `authApps->exports` | `create($id, $stepUpToken)` (an `auth_users:export` step-up), `get`, `latest($id, $stepUpToken)` (the newest export; with an `auth_users:export` step-up, a fresh download link for the key that requested it), `download($tokenOrUrl)` (a string; the link works once, for 15 minutes) |

These routes are in `Honkio\Endpoints::ALL` like every other, except the export download link, which is in `Honkio\Endpoints::UNCHECKED` (it is not an API-key operation, so the API's OpenAPI document leaves it out). `Honkio\Endpoints::AUTH` lists all of them (`NOT_LAUNCHED` is its deprecated old name).

### Signing users in

Each app is a standard OpenID Connect provider whose issuer is `https://` plus its hostname: run the authorization code flow with PKCE using any OIDC client (on Laravel, `honkio/laravel` has a Socialite provider). `Honkio\Auth\HonkioAuth` checks the tokens and keeps sessions alive (it needs the `openssl` extension):

```php
use Honkio\Auth\HonkioAuth;
use Honkio\Auth\TokenSet;
use Honkio\Exception\TokenVerificationException;

$auth = new HonkioAuth([
    'issuer' => 'https://login.example.ca',
    'client_id' => getenv('HONKIO_AUTH_CLIENT_ID'),
    'client_secret' => getenv('HONKIO_AUTH_CLIENT_SECRET'), // leave out for a public client
    'cache' => $cache, // a Honkio\Auth\Cache shared across requests (APCu, Redis)
]);

// Your API: check the bearer token.
try {
    $claims = $auth->verifyAccessToken($bearerToken); // sub, sid, scope, org_id, ...
} catch (TokenVerificationException $e) {
    http_response_code(401); // $e->reason says why
}

// After the code exchange: check the tokens (with the nonce you sent) and keep them server-side.
$_SESSION['honkio'] = $auth->tokenSetFromResponse($tokenResponse, $nonce)->toArray();

// On each request: refresh when needed.
$result = $auth->refresh(TokenSet::fromArray($_SESSION['honkio']));
if (!$result->isActive()) {
    unset($_SESSION['honkio']); // signed out: the refresh was refused, or HonkIO was down for too long
} elseif ($result->changed()) {
    $_SESSION['honkio'] = $result->tokens->toArray();
}
```

Every check is local to one app: the signature must come from the app's published ES256 keys, `iss` must be exactly the app's issuer, `aud` the app's client id, and an access token must be typed `at+jwt`, so a token for another app never passes.

**Outages.** Users already signed in stay signed in while HonkIO is down. Tokens are checked against cached keys (a fetched copy is used for 5 minutes and kept for a week). `refresh()` returns `kept` (reason `unreachable`, `isOffline()` true) when HonkIO can't be reached (a connection error, a timeout or a 5xx) and keeps the session on its current tokens for at most 24 hours past the access token's expiry, then `ended` (`outage_limit`). A 429 or 408 from HonkIO is neither an outage nor a refusal: `refresh()` returns `kept` with reason `busy`, so the current tokens serve that request only and the next request asks again, within the same 24-hour limit. A 401 means HonkIO refused your client secret (rotated or mistyped), not the session: `kept` with reason `invalid_client`, and a line in PHP's error log at most once a minute, so a deploy with the right secret picks every session up. A refresh HonkIO refuses (the session was revoked, the user blocked or deleted, or removed from the organization) is `ended` (`rejected`) at once. Once 3 different sessions in a row can't reach the app's issuer within 10 seconds, its refreshes return `kept` without calling HonkIO for 15 seconds, and cached keys and discovery are used without refetching, so requests don't each wait on a timeout. That pause is kept in the cache under the app's issuer and client id: every PHP process sharing the cache sees it, another app never does, and a 429 or 408 never starts it. New sign-ins need HonkIO to be up.

**Refresh tokens rotate**: always keep the newest. HonkIO answers a request a few seconds behind, or one retry a day after a lost reply, with the same new tokens, and ends the whole session on any other reuse. Don't rely on that for two requests at once: `refresh()` remembers each result for 2 seconds in the cache and hands it to a second request carrying the same old token, and with several PHP processes you should also hold a lock per session around it. If you serialise refreshes per session yourself, pass `'remember_refreshes' => false` so live tokens are never handed out by refresh token alone. Keep tokens in server-side sessions only, never in a cookie the browser can read or in logs (`var_dump` of a `TokenSet` redacts them).

**Signing out.** `revoke($refreshToken)` ends the session at HonkIO (RFC 7009): its refresh token stops working, so its access tokens are not renewed. It first deletes the refresh memo for that token from the cache, so a request still carrying the token it replaced is not handed the session. It succeeds whether or not HonkIO knew the token, and throws `IssuerUnavailableException` when HonkIO can't be reached (forget the session on your side anyway). To delete entries rather than overwrite them with an empty value that expires at once, have your cache implement `Honkio\Auth\DeletableCache` (`delete($key)`); `InMemoryCache` does.

```php
$tokens = TokenSet::fromArray($_SESSION['honkio']);
unset($_SESSION['honkio']);
if ($tokens->refreshToken !== null) {
    try {
        $auth->revoke($tokens->refreshToken);
    } catch (Honkio\Exception\HonkioException) {
        // signed out here; HonkIO ends the session when the refresh token expires
    }
}
header('Location: ' . $auth->logoutUrl($tokens->idToken, 'https://app.example.ca/'));
```

`logoutUrl($idToken, $postLogoutRedirectUri, $state)` is where to send the browser after ending your own session.

## Development

```sh
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
```

Inside the HonkIO monorepo the tests read `web/generated/openapi.json` and fail when a route the SDK calls is missing from the API; in a standalone clone those tests skip.

## Testing

The SDK classes are `final`, so they cannot be mocked. Build a `Honkio` with a Guzzle `MockHandler` instead and bind it where your code expects the client:

```php
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

$mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{"id":"msg_1"}')]);
$honkio = new Honkio\Honkio('test-key', ['http_client' => new Client(['handler' => HandlerStack::create($mock)])]);
```

## License

MIT
