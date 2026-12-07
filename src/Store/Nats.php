<?php

declare(strict_types=1);

namespace Utopia\Feed\Store;

use Utopia\CloudEvents\CloudEvent;
use Utopia\Feed\Appendable;
use Utopia\Feed\Exception\Invalid;
use Utopia\Feed\Exception\Transport;
use Utopia\Feed\Id;
use Utopia\Feed\Store;
use Utopia\NATS\Connection;
use Utopia\NATS\Exception\JetStreamException;
use Utopia\NATS\Exception\NatsException;
use Utopia\NATS\Exception\NoRespondersException;
use Utopia\NATS\JetStream\DiscardPolicy;
use Utopia\NATS\JetStream\JetStream;
use Utopia\NATS\JetStream\RetentionPolicy;
use Utopia\NATS\JetStream\StorageType;
use Utopia\NATS\JetStream\StreamConfig;
use Utopia\NATS\Message;
use Utopia\NATS\Request;

/**
 * A feed kept in a NATS JetStream stream: one stream per feed, capped at
 * `maxSize` messages and optionally `maxAge` seconds, oldest dropped first.
 *
 * A position is `<ms>-<seq>`: the producer's clock when it appended, then the
 * stream sequence JetStream assigned. A read checks both against the event it
 * names: a position from another backend (a Redis stream id is also
 * `<ms>-<seq>`) or from before the stream was recreated names no event here,
 * and reads from the oldest retained event instead of skipping or stalling.
 *
 * Only {@see append()} creates or updates the stream. Readers treat a missing
 * stream as an empty feed, so a server that comes up before any producer
 * serves empty batches instead of failing.
 */
class Nats extends Store implements Appendable
{
    /** JetStream's "stream not found" error code. */
    private const int STREAM_NOT_FOUND = 10059;

    /** JetStream's "no message found" error code. */
    private const int MESSAGE_NOT_FOUND = 10037;

    private const float REQUEST_TIMEOUT = 5.0;

    /**
     * Streams this process has created or updated, keyed by stream name with
     * the config they were given, so a producer pays for it once and not on
     * every append. A pool builds a fresh store per checkout, so this is
     * per-process, not per-instance.
     *
     * @var array<string, string>
     */
    private static array $ensured = [];

    private readonly JetStream $jetStream;

    /**
     * @param int        $replicas How many servers keep a copy of the stream.
     * @param float|null $maxAge   Seconds an event is retained for, on top of the `maxSize` cap. Null keeps events until the cap drops them.
     */
    public function __construct(
        protected readonly Connection $connection,
        string $name,
        int $maxSize = self::MAX_SIZE,
        int $pollInterval = self::POLL_INTERVAL,
        protected readonly int $replicas = 1,
        protected readonly ?float $maxAge = null,
        protected readonly StorageType $storage = StorageType::File,
    ) {
        parent::__construct($name, $maxSize, $pollInterval);

        self::validate($name, $replicas, $maxAge);

        $this->jetStream = new JetStream($connection);
    }

    /**
     * @throws Invalid When the name cannot be a stream name and subject token, or a limit is out of range.
     */
    public static function validate(string $name, int $replicas, ?float $maxAge): void
    {
        // Stream names and subject tokens both refuse `.`, `*`, `>` and
        // whitespace, and mapping those away would let two feeds share a
        // stream. A feed name that is not already a valid token is refused.
        if (\preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
            throw new Invalid("NATS feed names may only contain letters, digits, '_' and '-', got '{$name}'");
        }

        if ($replicas < 1) {
            throw new Invalid('NATS feed replicas must be at least 1');
        }

        if ($maxAge !== null && $maxAge <= 0) {
            throw new Invalid('NATS feed max age must be positive, or null for none');
        }
    }

    public function append(CloudEvent $event): string
    {
        $timestamp = (int) \floor(\microtime(true) * 1000);
        $payload = self::payload($timestamp, self::encode($event));

        $this->ensure();

        try {
            try {
                $ack = $this->jetStream->publish($this->subject(), $payload, expectedStream: $this->stream());
            } catch (NoRespondersException) {
                // Nothing stores the subject: the stream was deleted after this
                // process ensured it. Recreate it and try once more.
                unset(self::$ensured[$this->stream()]);
                $this->ensure();
                $ack = $this->jetStream->publish($this->subject(), $payload, expectedStream: $this->stream());
            }
        } catch (NatsException $error) {
            throw new Transport("Failed to append to the {$this->name} feed: {$error->getMessage()}", previous: $error);
        }

        return Id::encode($timestamp, $ack->sequence);
    }

    public function tip(): ?string
    {
        try {
            $message = $this->jetStream->getLastMessage($this->stream(), $this->subject());
        } catch (JetStreamException $error) {
            if (self::isMissing($error)) {
                return null;
            }

            throw new Transport("Failed to read the {$this->name} feed: {$error->getMessage()}", previous: $error);
        } catch (NatsException $error) {
            throw new Transport("Failed to read the {$this->name} feed: {$error->getMessage()}", previous: $error);
        }

        return Id::encode(self::timestamp($message->data), $message->sequence);
    }

    public function read(?string $lastEventId, int $limit): array
    {
        $lastEventId = $this->resolve($lastEventId);

        if ($limit < 1) {
            return [];
        }

        [$afterTimestamp, $after] = $lastEventId === null ? [0, 0] : Id::decode($lastEventId);

        try {
            $state = $this->jetStream->getStreamInfo($this->stream())->state;
        } catch (JetStreamException $error) {
            if (self::isMissing($error)) {
                return [];
            }

            throw new Transport("Failed to read the {$this->name} feed: {$error->getMessage()}", previous: $error);
        } catch (NatsException $error) {
            throw new Transport("Failed to read the {$this->name} feed: {$error->getMessage()}", previous: $error);
        }

        if ($state->messages === 0) {
            return [];
        }

        // A position past the end was not handed out by this stream: it came
        // from another backend (a Redis stream id is also `<ms>-<seq>`) or from
        // before the stream was deleted and recreated. Read what is retained.
        if ($after > $state->lastSeq) {
            return $this->read(null, $limit);
        }

        // Below the retention horizon reads what is left, as on every backend.
        $first = \max($after + 1, $state->firstSeq);
        $last = \min($state->lastSeq, $first + $limit - 1);

        // A position inside the stream must name the event at its sequence by
        // its clock too, or it is foreign in the same way. Fetch that event in
        // the same batch to check, even when nothing follows it yet.
        $verify = $after >= $state->firstSeq;

        if ($first > $last && !$verify) {
            return [];
        }

        $subject = "\$JS.API.STREAM.MSG.GET.{$this->stream()}";
        $requests = [];
        foreach (\range($verify ? $after : $first, \max($last, $after)) as $sequence) {
            $requests[] = new Request($subject, \json_encode(['seq' => $sequence], JSON_THROW_ON_ERROR));
        }

        /** @var array<int, array{int, string}> $entries */
        $entries = [];
        $failure = null;

        try {
            // One round trip for the whole range instead of one per event.
            $this->connection->requestBatch($requests, static function (int $index, Message|\Throwable $reply) use (&$entries, &$failure): void {
                if ($reply instanceof \Throwable) {
                    $failure ??= $reply;

                    return;
                }

                $data = \json_decode($reply->data, true);
                if (!\is_array($data)) {
                    $failure ??= new \UnexpectedValueException('Unreadable reply to a feed message get');

                    return;
                }

                $error = $data['error'] ?? null;
                if (\is_array($error)) {
                    // Dropped between the stream info and this get: the
                    // retention cap moved on. Its neighbours are still good.
                    if (($error['err_code'] ?? null) === self::MESSAGE_NOT_FOUND) {
                        return;
                    }

                    $description = $error['description'] ?? null;
                    $failure ??= new \UnexpectedValueException(\is_string($description) ? $description : 'JetStream error');

                    return;
                }

                $message = $data['message'] ?? null;
                $sequence = \is_array($message) ? ($message['seq'] ?? null) : null;
                $encoded = \is_array($message) ? ($message['data'] ?? '') : '';
                if (!\is_int($sequence) || !\is_string($encoded)) {
                    $failure ??= new \UnexpectedValueException('Unreadable reply to a feed message get');

                    return;
                }

                $payload = \base64_decode($encoded, true);
                $entries[$index] = [$sequence, $payload === false ? '' : $payload];
            }, self::REQUEST_TIMEOUT);
        } catch (NatsException $error) {
            throw new Transport("Failed to read the {$this->name} feed: {$error->getMessage()}", previous: $error);
        }

        if ($failure !== null) {
            throw new Transport("Failed to read the {$this->name} feed: {$failure->getMessage()}", previous: $failure);
        }

        \ksort($entries);

        if ($verify) {
            $named = \array_shift($entries);

            // The event at the position's sequence carries a different clock.
            // When it is missing, the cap dropped it between the stream info and
            // the get, and the position falls below the horizon like any other.
            if ($named !== null && $named[0] === $after && self::timestamp($named[1]) !== $afterTimestamp) {
                return $this->read(null, $limit);
            }

            if ($named !== null && $named[0] !== $after) {
                \array_unshift($entries, $named);
            }
        }

        $events = [];
        foreach ($entries as [$sequence, $payload]) {
            $fields = \json_decode($payload, true);

            $events[] = self::decode(
                Id::encode(self::timestamp($payload), $sequence),
                \is_array($fields) ? $fields : [],
            );
        }

        return $events;
    }

    /** The stream this feed lives in. */
    protected function stream(): string
    {
        return 'FEED_' . $this->name;
    }

    /** The subject its events are published on. */
    protected function subject(): string
    {
        return 'feed.' . $this->name;
    }

    /**
     * Create the stream, or bring an existing one to this store's limits.
     *
     * @throws Transport
     */
    private function ensure(): void
    {
        $config = new StreamConfig(
            name: $this->stream(),
            subjects: [$this->subject()],
            description: "Feed {$this->name}",
            retention: RetentionPolicy::Limits,
            maxMsgs: $this->maxSize,
            maxAge: $this->maxAge,
            storage: $this->storage,
            replicas: $this->replicas,
            discard: DiscardPolicy::Old,
        );

        $fingerprint = \json_encode($config->toArray(), JSON_THROW_ON_ERROR);

        if ((self::$ensured[$this->stream()] ?? null) === $fingerprint) {
            return;
        }

        try {
            $this->jetStream->createOrUpdateStream($config);
        } catch (NatsException $error) {
            throw new Transport("Failed to provision the {$this->name} feed: {$error->getMessage()}", previous: $error);
        }

        self::$ensured[$this->stream()] = $fingerprint;
    }

    /**
     * The stored message: the event's fields plus the producer's clock, which
     * {@see read()} needs to give back the same position {@see append()} did.
     *
     * @param array<string, string> $fields
     */
    private static function payload(int $timestamp, array $fields): string
    {
        return \json_encode(['ms' => (string) $timestamp] + $fields, JSON_THROW_ON_ERROR);
    }

    private static function timestamp(string $payload): int
    {
        $fields = \json_decode($payload, true);
        $timestamp = \is_array($fields) ? ($fields['ms'] ?? '0') : '0';

        return \is_numeric($timestamp) ? (int) $timestamp : 0;
    }

    private static function isMissing(JetStreamException $error): bool
    {
        return \in_array($error->apiError?->errCode, [self::STREAM_NOT_FOUND, self::MESSAGE_NOT_FOUND], true);
    }
}
