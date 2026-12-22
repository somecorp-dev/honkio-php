<?php

declare(strict_types=1);

namespace Honkio\Resource;

use Honkio\Http\HttpClient;

/**
 * The picture message (MMS) switches: one for the account and one for each
 * number. Each turns sending and receiving pictures on together, and pictures
 * go through on a number only while both are on. Send pictures with
 * {@see Messages::send()}. Changing a switch needs a live key.
 */
final class PictureMessages
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * The account switch (`enabled`, `disabled_by_support`) and each number's:
     * `active` says whether pictures go through on that number now.
     *
     * @return array<mixed>
     */
    public function get(): array
    {
        return $this->http->callArray('GET', '/v1/picture-messages', []);
    }

    /**
     * The account switch: `['enabled' => true]`. On turns no number on; off
     * stops pictures on every number and keeps each number's own switch.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function update(array $params): array
    {
        return $this->http->callArray('PATCH', '/v1/picture-messages', [], [], $params);
    }

    /**
     * One number's switch, by the number's id: `['enabled' => true]`. Returns
     * every switch after the change.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function updateNumber(string $id, array $params): array
    {
        return $this->http->callArray('PATCH', '/v1/picture-messages/numbers/{id}', ['id' => $id], [], $params);
    }
}
