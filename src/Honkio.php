<?php

declare(strict_types=1);

namespace Honkio;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Honkio\Exception\InvalidArgumentException;
use Honkio\Http\HttpClient;
use Honkio\Resource\AuthApps;
use Honkio\Resource\AutoTopup;
use Honkio\Resource\Batch;
use Honkio\Resource\BusinessVerification;
use Honkio\Resource\Codes;
use Honkio\Resource\ConsentBatches;
use Honkio\Resource\Consents;
use Honkio\Resource\Domains;
use Honkio\Resource\EmailTemplates;
use Honkio\Resource\Emails;
use Honkio\Resource\Messages;
use Honkio\Resource\MonthlyBilling;
use Honkio\Resource\Notifications;
use Honkio\Resource\Notify;
use Honkio\Resource\Push;
use Honkio\Resource\Recipients;
use Honkio\Resource\Schedules;
use Honkio\Resource\SecureMessages;
use Honkio\Resource\OptInConfirmations;
use Honkio\Resource\PhoneNumbers;
use Honkio\Resource\PictureMessages;
use Honkio\Resource\Pricing;
use Honkio\Resource\SendLimit;
use Honkio\Resource\Suppressions;
use Honkio\Resource\Templates;
use Honkio\Resource\TollFreeVerifications;
use Honkio\Resource\TopupCapRequests;
use Honkio\Resource\Verify;
use Honkio\Resource\Webhooks;

/**
 * The HonkIO client.
 *
 * ```php
 * $honkio = new Honkio\Honkio();   // reads HONKIO_API_KEY
 * $honkio->messages->send(['from' => '+1416XXXXXXX', 'to' => '+1613XXXXXXX', 'body' => 'Hi']);
 * ```
 */
final class Honkio
{
    public const VERSION = '0.10.0';
    public const DEFAULT_BASE_URL = 'https://api.honkio.ca';

    public readonly Emails $emails;
    /** Push notifications: apps, device tokens and sends. */
    public readonly Push $push;
    /** Notify: one notification through push, SMS or email, whichever delivers first. */
    public readonly Notify $notify;
    public readonly Notifications $notifications;
    /** Recipient profiles: contact details for your users, keyed by your own user id. */
    public readonly Recipients $recipients;
    /** Recurring sends: a cron or nth-weekday rule that makes a normal send at each occurrence. */
    public readonly Schedules $schedules;
    /** Secure messages: text and files stored encrypted in Canada, read by one recipient after a one-time code. */
    public readonly SecureMessages $secureMessages;
    public readonly Batch $batch;
    public readonly Domains $domains;
    public readonly Suppressions $suppressions;
    /** Templates with every part (email, SMS, push) in English and French (/v1/templates). */
    public readonly Templates $templates;
    /**
     * Email templates (/v1/email-templates): templates with an email part, in their email-only shape.
     *
     * @deprecated Use $templates (/v1/templates).
     */
    public readonly EmailTemplates $emailTemplates;
    public readonly Messages $messages;
    /** The picture message (MMS) switches, for the account and each number. */
    public readonly PictureMessages $pictureMessages;
    public readonly PhoneNumbers $phoneNumbers;
    public readonly TollFreeVerifications $tollFreeVerifications;
    public readonly BusinessVerification $businessVerification;
    public readonly AutoTopup $autoTopup;
    public readonly MonthlyBilling $monthlyBilling;
    public readonly SendLimit $sendLimit;
    public readonly Pricing $pricing;
    public readonly TopupCapRequests $topupCapRequests;
    public readonly Codes $codes;
    public readonly Verify $verify;
    public readonly Consents $consents;
    public readonly ConsentBatches $consentBatches;
    public readonly OptInConfirmations $optInConfirmations;
    public readonly Webhooks $webhooks;
    /** HonkIO Auth: hosted sign-in apps, their users, organizations and settings. */
    public readonly AuthApps $authApps;

    private readonly string $baseUrl;

    /**
     * @param string|null $apiKey Falls back to the HONKIO_API_KEY environment variable.
     * @param array{base_url?: string, timeout?: float|int, http_client?: ClientInterface, max_retries?: int, max_retry_delay?: float|int} $options
     *        base_url defaults to https://api.honkio.ca; timeout (seconds) to 30;
     *        http_client to a new Guzzle client. max_retries (default 2, 0 turns
     *        retrying off) is how often a refusal that waiting fixes
     *        (NUMBER_RATE_LIMITED, CARRIER_THROTTLED, CARRIER_UNAVAILABLE,
     *        ATTACHMENT_SCAN_UNAVAILABLE, RATE_LIMITED) or a connection error is retried; a wait longer than
     *        max_retry_delay seconds (default 60) is not waited out.
     *
     * @throws InvalidArgumentException when there is no API key, or a retry option is negative.
     */
    public function __construct(#[\SensitiveParameter] ?string $apiKey = null, array $options = [])
    {
        $key = $apiKey;
        if ($key === null || $key === '') {
            $env = getenv('HONKIO_API_KEY');
            $key = is_string($env) ? $env : '';
        }
        // A programming error: fail at construction, not on the first call.
        if ($key === '') {
            throw new InvalidArgumentException('Missing HonkIO API key: pass it to new Honkio($key) or set HONKIO_API_KEY.');
        }

        $baseUrl = rtrim($options['base_url'] ?? self::DEFAULT_BASE_URL, '/');
        $client = $options['http_client'] ?? new Client();
        $http = new HttpClient(
            $key,
            $baseUrl,
            $client,
            (float) ($options['timeout'] ?? 30.0),
            $options['max_retries'] ?? HttpClient::DEFAULT_MAX_RETRIES,
            (float) ($options['max_retry_delay'] ?? HttpClient::DEFAULT_MAX_RETRY_DELAY),
        );

        $this->emails = new Emails($http);
        $this->push = new Push($http);
        $this->notify = new Notify($http);
        $this->notifications = new Notifications($http);
        $this->recipients = new Recipients($http);
        $this->schedules = new Schedules($http);
        $this->secureMessages = new SecureMessages($http);
        $this->batch = new Batch($http);
        $this->domains = new Domains($http);
        $this->suppressions = new Suppressions($http);
        $this->templates = new Templates($http);
        $this->emailTemplates = new EmailTemplates($http);
        $this->messages = new Messages($http);
        $this->pictureMessages = new PictureMessages($http);
        $this->phoneNumbers = new PhoneNumbers($http);
        $this->tollFreeVerifications = new TollFreeVerifications($http);
        $this->businessVerification = new BusinessVerification($http);
        $this->autoTopup = new AutoTopup($http);
        $this->monthlyBilling = new MonthlyBilling($http);
        $this->sendLimit = new SendLimit($http);
        $this->pricing = new Pricing($http);
        $this->topupCapRequests = new TopupCapRequests($http);
        $this->codes = new Codes($http);
        $this->verify = new Verify($http);
        $this->consents = new Consents($http);
        $this->consentBatches = new ConsentBatches($http);
        $this->optInConfirmations = new OptInConfirmations($http);
        $this->webhooks = new Webhooks($http);
        $this->authApps = new AuthApps($http);
        $this->baseUrl = $baseUrl;
    }

    /**
     * var_dump and print_r show the base URL, never the key (which only the
     * HttpClient holds, and which redacts itself too).
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['apiKey' => '[redacted]', 'baseUrl' => $this->baseUrl];
    }
}
