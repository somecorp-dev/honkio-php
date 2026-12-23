# Changelog

Versions are published to Packagist from a read-only mirror by hand; a version without a date is not published yet.

## 0.10.2

### Fixed

- A send the API is still working on after a timeout is waited out instead of reported as failed: `EMAIL_IDEMPOTENCY_IN_PROGRESS` and `PUSH_IDEMPOTENCY_IN_PROGRESS` (409) are retried with the same idempotency key, and so is a 502, 503 or 504 from a gateway (no HonkIO code), on a GET or a send with an idempotency key only. A request without a key is still never repeated after one.

### Added

- Webhooks: `message.received` can carry `matched_keyword`, the `id` and `word` of your own SMS keyword that the text matched, or null. HonkIO answers those texts itself, so skip them if your code replies to texts too. Keywords are set up in the dashboard, not through this SDK.
- When a send's outcome is unknown (no answer, a 409 or a 5xx), the exception's `$idempotencyKey` holds the key it carried, including one the client made. Pass it on your next try so the send can't go out or be charged twice.

## 0.10.1 (2026-12-22)

### Fixed

- HonkIO Auth: a refresh answered 401 (`invalid_client`: the client secret was rotated or mistyped) no longer signs users out. The session is kept within the same 24-hour limit as in an outage, with status `kept` and reason `invalid_client`, and an error is logged at most once a minute.
- HonkIO Auth: tokens from a refresh or a sign-in callback signed with a key published moments ago make the helpers fetch the signing keys again at once, instead of being refused. Tokens a caller presents still can't cause extra fetches.

## 0.10.0 (2026-12-22)

### Added

- Picture messages (MMS). `messages->send(['pictures' => [['content' => $base64]]])` sends 1 to 5 JPEG, PNG or GIF pictures, up to 10 MB each and 20 MB together; `body` is then an optional caption. One flat price however many pictures or long the caption (`picture_message_price_cents` and `picture_message_inbound_price_cents` in `pricing->get()`). `messages->picture($id, $position)` downloads one picture's bytes, sent or received, and a message carries `pictures` (position, type, size, dimensions and url). A recurring schedule's `sms` or `group_sms` target takes `pictures` the same way; `schedules->get()` returns them and `schedules->list()` leaves them out.
- `pictureMessages->get()`, `update(['enabled' => $on])` and `updateNumber($id, ['enabled' => $on])` read and change the switches: one for the account and one for each number, each turning sending and receiving pictures on together. Changing one needs a live key.
- New error codes: `PICTURE_MESSAGES_OFF` (403, a switch is off), `PICTURE_REFUSED` (422, `details.reason`) and `PICTURE_MESSAGES_COMING_SOON` (501, until picture messages are available). `ATTACHMENT_MALWARE_DETECTED` and `ATTACHMENT_SCAN_UNAVAILABLE` cover pictures too. The `message.received` event has `pictures` on a picture message, beside `media_count`.

### Changed

- A Verify code's text is charged when it is sent, and the verification fee (`verification_upcharge_cents`) only when the code is entered correctly: a code that expires, is replaced or runs out of attempts never pays it. `cost_cents` on a verification is the text until then, and the text plus the fee once it is `verified`. A live start needs a balance that covers the text, its fee and the fees of other pending codes (`INSUFFICIENT_BALANCE`). `verification_cost_cents` is what a successful one-segment verification costs in all. The transaction ledger records the fee as `verification_fee`.
- `ATTACHMENT_SCAN_UNAVAILABLE` (503) is retried like `CARRIER_UNAVAILABLE`: after its `Retry-After` (60 seconds), with the same idempotency key, within `max_retries` and `max_retry_delay`. If retrying does not help it throws `InternalServerException` as before.
- The API now checks every email attachment and every secure message file for malware before anything is sent, stored or charged. New error codes: `ATTACHMENT_MALWARE_DETECTED` (422, `details.filename` and `details.signature`), `EMAIL_ATTACHMENT_NOT_SCANNABLE` (422, an email archive too deep or too large to scan completely), `SECURE_MESSAGE_FILE_TYPE_REFUSED` (422, `details.reason`: `executable`, `macros`, `encrypted`, `web_page`, `type` or `too_complex`) and `ATTACHMENT_SCAN_UNAVAILABLE` (503, `Retry-After`). `EMAIL_ATTACHMENT_TYPE_BLOCKED` now also covers a program or script recognized by its content, whatever its name. The 422s are never retried.

## 0.9.0 (2026-12-21)

### Added

- Secure SMS and secure email (`/v1/secure-messages`), now available: `secureMessages->send([...])` stores the text and files encrypted at rest in Canada and sends the recipient a notice with a link; they read it on a HonkIO page after a one-time code. Fields: `to`, `from`, `body`, `attachments`, `expires_in` or `expires_at`, `secret`, `code_to`, `code_from`, `reference`, `language`, `metadata`. `secureMessages->list([...])`, `get($id)` (with the event timeline), `resend($id)` (a new link and a fresh notice) and `revoke($id)` (deletes the content at once). `content($id)` reads what you sent, file names included, and needs the separate `secure_message_content` permission (dashboard Owners, Admins and the sending member have it; an API key only if it was created with it; an agent (OAuth) connection never). A test key sends nothing and the answer carries `link` and `test_code`; a test message shows "Test sender" and a test banner, expires within 1 hour (a longer expiry is shortened), carries at most 1 MB of files, and an account can make 100 in any 24 hours. `reference` is up to 40 characters of letters, digits, spaces and # - _ ' , ( ) only (never a link), and the secret's prompt is one line that may not hold a web or email address, an IP address or a domain name. `secureMessages->send()` gets a generated Idempotency-Key like the other sends; `resend()` is never retried automatically (a retry would send a second notice and charge again). A resend whose notice cannot be delivered is refunded and does not count toward the 5; the message then locks if an earlier notice was delivered or opened, or fails with everything refunded if none was. The routes are listed in `Endpoints::SECURE_MESSAGES`.
- `secureMessages->get($id)` carries `can_read_content`: whether `content($id)` would answer this caller. While HonkIO support has switched secure messages off for an account, sending or resending throws `SECURE_MESSAGES_DISABLED` (403), and recipients cannot open messages already sent while it is off (their links work again if it is switched back on before the messages expire) (`account.secure_messages_disabled` on `GET /v1/accounts/me`, which the SDK does not wrap, says so).
- `secureMessages->list([...])` takes `channel` (`sms` or `email`) to list only Secure SMS or only secure email.

### Changed

- An API key created without `permissions` no longer inherits opt-in permissions (`codes`, `secure_message_content`) from the key that created it; ask for them by name.

## 0.8.0 (2026-12-19)

### Added

- `schedules`: recurring sends (`/v1/schedules`). `create`, `preview` (the next five occurrences a rule would make), `list`, `get` (with `next_runs` and `last_run`), `update`, `pause`, `resume`, `skip` (the next occurrence only), `delete` and `runs`. A schedule's `rule` is a 5-field `cron` or an `nth_weekday` (`weekday`, `nth` 1-4 or -1, `time`), run in an IANA `timezone`; its `target` is one of `sms`, `email`, `push`, `notify` or `group_sms` with that endpoint's body. Each run is charged and checked when it goes out, as a send you make yourself. `starts_at` and `ends_at` take a `DateTimeInterface` or an ISO 8601 string. Listed in `Honkio\Endpoints`.
- `WebhookEvents` gain the webhook events `schedule.run.succeeded`, `schedule.run.refused`, `schedule.paused` and `schedule.ended`.
- `schedules->create($params, $idempotencyKey)` sends an Idempotency-Key, generated per call when you give none and kept across the SDK's retries: a retried create returns the first schedule instead of making a second one (which would send every occurrence twice).
- `sched:` is a reserved Idempotency-Key prefix, like `notify:`: HonkIO uses it for the sends a schedule makes, so do not start your own keys with it.
- A schedule's `paused_reason` can be `admin_disabled`: HonkIO support switched recurring schedules off for the account, and creating, resuming or editing a schedule to send throws `SCHEDULES_DISABLED` (403) until support switches them back on.

## 0.7.0 (2026-12-08)

### Added

- `codes->send(['to' => ..., 'body' => ...])` sends a sign-in code you were given, such as an identity provider's multi-factor text (`POST /v1/codes`), from one of your local numbers. No consent record is needed and the body is never stored. It needs a key with the Sign-in codes product. Refusals throw as usual: `CODE_MESSAGE_INVALID` (`details['reason']`), `NO_SENDING_NUMBER`, `NUMBER_RATE_LIMITED`, `OPT_OUT_BLOCKED` and `BUSINESS_VERIFICATION_REQUIRED`. It takes no idempotency key and is never retried. Listed in `Honkio\Endpoints`.
- Messages gain `is_sign_in_code`: true for a message sent with `codes->send`, whose `body` is `null`.

## 0.6.0 (2026-11-24)

### Added

- `monthlyBilling->get()` reads monthly billing (`GET /v1/monthly-billing`), an option HonkIO staff switch on for an approved account: `billing_mode` (`prepaid` or `monthly`), `status` (`off`, `awaiting_card`, `active`, `retrying` or `held`) and `held_reason`, `credit_limit_cents`, `amount_owed_cents`, the saved `card`, `next_charge_at`, `pay_now` (the amount to pay after a failed charge) and the 6 most recent `charges`. Read-only. Listed in `Honkio\Endpoints`.
- The account document (`GET /v1/accounts/me` and `/v1/accounts/{id}`) gains `billing_mode`, `credit_limit_cents`, `amount_owed_cents` and `monthly_billing_status`. On monthly billing `balance_cents` goes below zero, down to the credit limit.
- `WebhookEvents` gains `account.monthly_charge_succeeded`, `account.monthly_charge_failed` and `account.monthly_billing_held`.
- `webhooks->sendTest($id)` sends one signed `webhook.test` event to an endpoint now, active or not, and returns what it answered (`delivered`, `http_status`, `error_reason`). The attempt shows in `deliveries`; it is not retried and does not change the endpoint's health. At most 10 a minute per account. Listed in `Honkio\Endpoints`.
- `suppressions->list(['address' => ...])` looks up one full address, matched exactly whatever its case: the page holds its suppression, or nothing.
- `webhooks->deliveries($id, ['cursor' => ...])` pages: the response carries `next_cursor` (`null` on the last page); pass it back as `cursor` for the next page. Without a cursor the first page is as before.

## 0.5.0 (2026-11-17)

### Added

- `pricing->get()` reads the current prices (`GET /v1/pricing`): CAD cents per SMS segment (`message_cost_cents`), per typical verification (`verification_cost_cents`), number rent and fees, inbound SMS, and the email and push prices in millicents while those products are available. Listed in `Honkio\Endpoints`.
- Verifications carry `test_code`: on a TEST verification the code that completes it (all zeros, `code_length` digits), `null` on a LIVE one.
- A wrong code on `verify->check()` is unchanged for the SDK (`$e->details['attempts_remaining']`): the API now sends it under `details` as well as beside the error envelope.

## 0.4.0 (2026-11-06)

### Added

- Web push (browser notifications), held back until push launches: `push->devices->register()` takes `'platform' => 'web'` with the browser's `subscription` (its `toJSON()`), in place of a `token`; `push->web->setVapidKeys($appId, $params)` generates or imports a push app's VAPID key pair (the private key is never returned), and push apps gain `web` (`vapid_public_key`) and `web_push_subject`.
- `WebhookEvents::ALL` gains `push_app.vapid_key_replaced`: one event when a push app's web push (VAPID) key pair is replaced, with how many browsers it retired in each mode. Push is held back until it launches.
- Sending from a stored template on every channel: `messages->send()` and `push->send()` take `template` (a template's id or alias), `variables` and `language` (`en` or `fr`) in place of their own text, and send that template's SMS or push part, rendered. `emails->send()` and `batch->send()` take `language` next to `template`. An empty `variables` array is sent as a JSON object. A language without the part uses the template's default language's; a template with no part for the channel answers `TEMPLATE_CHANNEL_MISSING`. A retry with the same Idempotency-Key replays a template SMS even after the template was changed, republished or deleted; the same key with another template, other variables or another language is `IDEMPOTENCY_KEY_REUSED`. The match is strict: the template's id and its alias, `1` and `"1"` as a variable value, and a language left out and the default language named are different requests. A group send's members are bound the same way: a live group send retried within 24 hours is answered with its first response as before, and a test-mode group send, or a live one retried after those 24 hours, replays its members or answers `IDEMPOTENCY_KEY_REUSED` for different variables.
- **Breaking:** `templates` now manages all templates (`/v1/templates`): `create()`, `get()`, `list()`, `update()`, `publish()`, `rollback()`, `versions()` and `remove()` for templates with an email, SMS and push part in English, French or both, with a `default_language`. This is how to make an SMS-only, push-only or French template from code. The email-only resource (`/v1/email-templates`, which shows only templates with an email part) is now `emailTemplates` (deprecated), with the same methods as before. The `parts` shape (per language, `email`, `sms` and `push`, each a part or `null`) is declared as PHPStan array shapes on `create()` and `update()`; an empty `parts` array is sent as a JSON object.
- Notify, held back until it launches like push (the API answers `501 NOTIFY_COMING_SOON` until then): `notify->send([...])` tries push, SMS and email in your order until one delivers and answers the notification (`pending` while a push or an email is being sent); `notifications->get($id)` and `notifications->list([...])` read the log, each with its `attempts` and their reasons; `recipients->upsert($userId, [...])`, `update`, `get`, `list` and `delete` keep the contact details a notification is sent to. `notify->send()` gets a generated Idempotency-Key like the other sends. The routes are listed in `Endpoints::NOTIFY`.
- Scheduled SMS, as email has it: `$honkio->messages->send([..., 'scheduled_at' => ...])` (an ISO 8601 string or a `DateTimeInterface`, 1 minute to 30 days ahead) accepts the message as `SCHEDULED` and charges it now; `messages->update($id, ['scheduled_at' => ...])` moves it and `messages->cancel($id)` cancels it and refunds the charge. Listed in `Honkio\Endpoints`.
- Scheduled push on the same contract: `push->send([..., 'scheduled_at' => ...])` comes back `scheduled` and is charged now; `push->update($id, [...])` moves it and `push->cancel($id)` cancels it and refunds what it reserved.
- A late-send limit for scheduled SMS and push: `messages->send`, `push->send`, `messages->update` and `push->update` take `expires_at` (an ISO 8601 string or a `DateTimeInterface`, only with `scheduled_at`, 1 minute to 24 hours after it; `null` on `update` resets it to the default). A scheduled send that cannot go out by then (by default `scheduled_at` plus 24 hours) fails with `SCHEDULED_SEND_EXPIRED` and is refunded. A due scheduled SMS the carrier throttles or cannot reach is tried again until then instead of failing.
- `WebhookEvents::ALL` gains `message.cancelled`, `message.rescheduled`, `push.cancelled` and `push.rescheduled`.

### Changed

- **Breaking:** push payload encryption now uses a key per device instead of one per app. `push->encryption` (`set()`, `listKeys()`, `createKey()`, `activateKey()`, the per-app key resource, class `PushEncryption`) is removed: push is not launched yet. `push->devices->register()` takes `encryption_public_key` (the public key the HonkIO Swift or Android push package generated on the device; `null` removes the stored key) and the device it returns has `encryption_key_id`. `push->apps->create()` and `push->apps->update()` take `require_encryption`, and a push app has `require_encryption` in place of `encryption_enabled`: `true` refuses a device without a key with `ENCRYPTION_KEY_MISSING`, never sent in plaintext and never charged. Each delivery gains `encrypted`, and a push's `encrypted` is now the app's `require_encryption` when it was sent.
- Scheduling an SMS (`messages->send()` with `scheduled_at`, or a scheduled group send) can now be refused with `429 SCHEDULED_LIMIT_REACHED`: an account holds at most 10,000 scheduled live messages and 1,000 scheduled test messages at once, one per member of a scheduled group send. `details` carries `mode`, `limit`, `scheduled` and `requested`; nothing is scheduled or charged. It is never retried.
- `messages->send()` with neither `body` nor `template` still throws `UnprocessableEntityException` (`VALIDATION_ERROR`), but its `details` is now `['formErrors' => [...], 'fieldErrors' => ['body' => [...]]]` rather than a list of JSON Schema errors. `variables` or `language` without a template, or a template together with `body` (or with a push's `title` or `body`), is now refused with `VALIDATION_ERROR`; before, the stray keys were dropped.
- The `push->keys` doc comments say the active and next keys, and that making the next key active retires the previous one.

## 0.3.1 (2026-11-02)

### Changed

- Accepts `guzzlehttp/guzzle` 8 as well as 7 (`^7.8 || ^8.0`).

### Security

- `var_dump`, `print_r` and `debug_zval_dump` no longer show the API key: `Honkio` and `Honkio\Http\HttpClient` answer with the base URL and `[redacted]`. `Honkio\Auth\HonkioAuth` and `Honkio\Auth\TokenRefresher` do the same for the client secret, and leave out the cache (which holds refreshed tokens).
- The API key and the client secret are marked `#[\SensitiveParameter]` on the constructors that take them (`Honkio`, `HttpClient`, `HonkioAuth`, `TokenRefresher`), so a stack trace shows `Object(SensitiveParameterValue)` in their place.

## 0.3.0 (2026-10-31)

### Added

- HonkIO Auth. `$honkio->authApps`: `create`, `list` (cursor pages), `get`, `update` (now also the sign-in methods, `passkey_scope`, `sms_from_number_id`, `send_from_email_domain_id`, and a `hostname` sent on its own, which moves the app to a new hostname once it is proven), `cancelHostnameChange`, `remove`, `rotateSecret`, `verifyDomain`, `uploadLogo($id, $bytes, $contentType)` (multipart), `removeLogo`, `signIns`, `signInPolicy`, `updateSignInPolicy`, and the nested `security`, `plan`, `organizations` (roles upserted with `putRole`), `invitations`, `users` (with `block`, `unblock`, `removeLikelyBots`, `sessions`, `signIns`, `passkeys`, `removePasskey`, `revokeSession`) and `exports` (`create($id, $stepUpToken)`, `get`, `latest($id, $stepUpToken)`, which with the step-up answers a fresh download link to the key that requested a ready export, and `download($tokenOrUrl)`). Listed in `Honkio\Endpoints::AUTH` (`NOT_LAUNCHED` is its deprecated old name).
- `Honkio\Auth\HonkioAuth`, for apps that sign users in with Honkio Auth: `verifyIdToken($jwt, $nonce)` and `verifyAccessToken($jwt)` check an ES256 signature against the app's published keys (cached, refetched when a token names a new key), the exact issuer, the app's client id as audience, the token type (`at+jwt` for access tokens) and the time claims; a failure throws `Honkio\Exception\TokenVerificationException` with a `reason`. `refresh(TokenSet)` applies the outage rule: a session is kept while Honkio can't be reached (a connection error, a timeout, a 5xx), for at most 24 hours past the access token's expiry, and ends as soon as Honkio refuses the refresh; a 429 or 408 keeps the tokens for that request only (`kept`, reason `busy`). A refresh's result is handed to a request with the same old refresh token for 2 seconds (`remember_refreshes` turns this off). Once 3 different sessions in a row can't reach an app's issuer within 10 seconds, that app's refreshes keep their sessions without calling Honkio for 15 seconds, and its cached keys and discovery are used without refetching; the pause is kept in the cache per issuer and client id, so it is shared by your PHP processes and never touches another app, and a 429 or 408 never starts it. `revoke($refreshToken)` ends the session at Honkio (RFC 7009) for sign-out, after deleting the refresh memo for that token. `tokenSetFromResponse()` and `logoutUrl()` help with the code exchange and sign-out. Keys and discovery live in a `Honkio\Auth\Cache` you can share across requests; signed-in users stay signed in on cached keys during an outage. Needs `ext-openssl`.
- `Honkio\Exception\IssuerUnavailableException`: the app's issuer could not be reached and nothing usable was cached.
- `Honkio\Auth\DeletableCache`: a `Cache` with `delete($key)`, which `revoke()` uses; a cache that implements only `Cache` keeps working (the entries are overwritten with an empty value that expires at once). `InMemoryCache` implements it.

## 0.2.0 (2026-10-17)

### Added

- Automatic retries, as in `@honkio/node` 0.8.0. `NUMBER_RATE_LIMITED`, `CARRIER_THROTTLED` and `CARRIER_UNAVAILABLE` are retried after the API's `Retry-After` (or `details['retry_after_seconds']`), or an exponential backoff with jitter when it names none; `RATE_LIMITED` and a `ConnectionException` only on a GET or a send with an idempotency key. Never retried: `CARRIER_TIMEOUT`, `DAILY_LIMIT_REACHED`, `FANOUT_LIMIT_REACHED`, `RECIPIENT_RATE_LIMITED`, `SENDING_PAUSED`, `NUMBER_QUEUE_FULL`, or any validation, consent or authentication error. Options `max_retries` (default 2; 0 turns retrying off) and `max_retry_delay` (default 60 seconds; a longer wait is not waited out). When retrying does not help, the last exception is thrown as usual.
- `messages->send`, `emails->send` and `batch->send` always send an `Idempotency-Key`: the one you pass, or else a generated UUID that stays the same on each retry of that call.
- `CARRIER_THROTTLED` (503, an `InternalServerException`): the carrier asked HonkIO to slow down and did not take the message. Nothing was charged.
- `sendLimit->get()` (`GET /v1/send-limit`): the daily cap and usage, per-recipient caps, probation, any pause, past volume requests, and `number_queues`, each number's carrier queue (`phone_number`, `parts_per_minute`, `queued_parts`, `clears_at`).
- A `Retry-After` given as an HTTP date is waited out until that time, as well as one given in seconds.
- `messages->send` returns `estimated_send_at` beside the message's fields: an estimate of when the carrier will start sending it (an ISO 8601 string; `null` in test mode and on a retry that returned an earlier send).

## 0.1.0 (2026-10-14)

First release, with the coverage of `@honkio/node` 0.7.0.

### Added

- SMS: `messages`, `phoneNumbers`, `tollFreeVerifications`, `optInConfirmations`, `verify`, `consents`, `consentBatches`.
- Email: `emails` (including `emails->received`), `batch`, `domains`, `suppressions`, `templates`.
- Account: `businessVerification`, `autoTopup`, `topupCapRequests`, `webhooks`.
- `Honkio\Webhook::verify()` and `Honkio\WebhookEvents::ALL`.
- Errors are exceptions, all implementing `Honkio\Exception\HonkioException`: `ApiException` with a subclass per HTTP status, `ConnectionException`, `InvalidArgumentException`, `SignatureVerificationException`.
- `Honkio\Endpoints::ALL`, the route table, checked against the API's OpenAPI snapshot by the test suite.
