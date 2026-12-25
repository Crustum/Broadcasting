<?php
declare(strict_types=1);

namespace Crustum\Broadcasting\Broadcaster;

use Cake\Log\Log;
use Crustum\Broadcasting\Exception\BroadcastingException;
use Crustum\Broadcasting\Trait\PusherChannelConventionsTrait;
use Exception;
use Psr\Http\Message\ServerRequestInterface;
use Redis;

/**
 * Redis Broadcaster
 *
 * Broadcasting implementation using Redis pub/sub.
 * Handles channel pattern matching and connection pooling.
 *
 * @package Crustum\Broadcasting\Broadcaster
 */
class RedisBroadcaster extends BaseBroadcaster
{
    use PusherChannelConventionsTrait;

    /**
     * Redis connection name.
     *
     * @var string
     */
    protected string $connection;

    /**
     * Redis client instance.
     *
     * @var mixed
     */
    protected mixed $redis;

    /**
     * Constructor.
     *
     * @param array{connection?: string, redis?: array{host?: string, port?: int, password?: string|null, database?: int}} $config Redis configuration
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $this->connection = $config['connection'] ?? 'default';
        $this->redis = $this->getRedisConnection();
    }

    /**
     * Authenticate a request for a channel.
     *
     * Guarded (`private-`/`presence-`) channels require an authenticated
     * user and a registered channel callback approving the access, like
     * the other drivers: authentication alone never grants a guarded
     * channel. Presence callbacks may return the member payload, which
     * becomes `user_info`; otherwise it is formatted from the user.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @throws \Crustum\Broadcasting\Exception\BroadcastingException When guarded channel has no authenticated user
     * @throws \Crustum\Broadcasting\Exception\InvalidChannelException When no callback matches or the callback denies access
     * @return mixed Authentication result
     */
    public function auth(ServerRequestInterface $request): mixed
    {
        $channelName = $this->getChannelNameFromRequest($request);

        if (!$channelName) {
            throw new BroadcastingException('Missing channel name', 400);
        }

        if (!$this->isGuardedChannel($channelName)) {
            return ['auth' => true];
        }

        $presence = str_starts_with($channelName, 'presence-');
        $user = $this->retrieveUserFromRequest($request, $channelName);
        if ($user === null) {
            throw new BroadcastingException(
                $presence
                    ? 'User not authenticated for presence channel'
                    : 'User not authenticated for private channel',
                401,
            );
        }

        $result = $this->verifyUserCanAccessChannel($request, $channelName);

        if ($presence) {
            return $this->authenticatePresenceChannel($channelName, $user, $result);
        }

        return ['auth' => true];
    }

    /**
     * Broadcast a message to channels.
     *
     * @param array<string> $channels Channel names
     * @param string $event Event name
     * @param array<string, mixed> $payload Message payload
     * @return void
     */
    public function broadcast(array $channels, string $event, array $payload = []): void
    {
        $channels = $this->formatChannels($channels);

        if ($channels === []) {
            Log::debug('RedisBroadcaster: No channels to broadcast to');

            return;
        }

        $this->logBroadcast($channels, $event, $payload);

        $socket = null;
        if (isset($payload['socket'])) {
            $socket = $payload['socket'];
            unset($payload['socket']);
        }

        $payload = $this->formatPayload($payload);
        $message = json_encode([
            'event' => $event,
            'data' => $payload,
            'socket' => $socket,
        ]);

        if ($message === false) {
            throw new BroadcastingException('Failed to encode message to JSON', 500);
        }

        Log::debug('RedisBroadcaster: Broadcasting', [
            'channels' => $channels,
            'event' => $event,
            'message' => $message,
        ]);

        try {
            $this->broadcastToMultipleChannels($channels, $message);
            Log::debug('RedisBroadcaster: Broadcast successful to ' . count($channels) . ' channels');
        } catch (Exception $exception) {
            Log::error('Redis broadcast failed', [
                'channels' => $channels,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);

            throw new BroadcastingException('Redis broadcast failed: ' . $exception->getMessage(), 500, $exception);
        }
    }

    /**
     * Broadcast multiple personalized messages via a single Lua eval.
     *
     * @param array<mixed> $broadcasts Event objects or flat broadcast specs
     * @param int $chunkSize Max channel/message pairs per eval
     * @return void
     */
    public function bulkBroadcast(array $broadcasts, int $chunkSize = 100): void
    {
        $normalized = $this->normalizeBulkBroadcasts($broadcasts);
        if ($normalized === []) {
            return;
        }

        $maxBatchSize = (int)($this->config['bulk']['max_batch_size'] ?? 100);
        if ($maxBatchSize < 1) {
            $maxBatchSize = 100;
        }

        $chunkSize = max(1, min($chunkSize, $maxBatchSize));

        foreach (array_chunk($normalized, $chunkSize) as $chunk) {
            $this->sendBulkToRedis($chunk);
        }
    }

    /**
     * Publish personalized bulk items with one Lua script call.
     *
     * ARGV layout: channel1, message1, channel2, message2, ...
     *
     * @param list<array{channel: string, event: string, data: array<string, mixed>, socket: string|null}> $batch Normalized items
     * @return void
     */
    protected function sendBulkToRedis(array $batch): void
    {
        $args = [];

        foreach ($batch as $item) {
            $channels = $this->formatChannels([$item['channel']]);
            $channelName = $channels[0] ?? $item['channel'];
            $payload = $item['data'];
            $socket = $item['socket'];

            $this->logBroadcast(
                [$channelName],
                $item['event'],
                $socket !== null ? $payload + ['socket' => $socket] : $payload,
            );

            $message = json_encode([
                'event' => $item['event'],
                'data' => $this->formatPayload($payload),
                'socket' => $socket,
            ]);

            if ($message === false) {
                throw new BroadcastingException('Failed to encode bulk message to JSON', 500);
            }

            $args[] = $channelName;
            $args[] = $message;
        }

        try {
            $this->getRedisConnection()->eval(
                $this->getBulkBroadcastScript(),
                $args,
                0,
            );
        } catch (Exception $exception) {
            throw new BroadcastingException(
                'Redis bulk broadcast failed: ' . $exception->getMessage(),
                500,
                $exception,
            );
        }
    }

    /**
     * Lua script for personalized bulk publish.
     *
     * ARGV odd indices = channels, even indices = messages.
     *
     * @return string
     */
    protected function getBulkBroadcastScript(): string
    {
        return <<<'LUA'
for i = 1, #ARGV, 2 do
    redis.call('publish', ARGV[i], ARGV[i + 1])
end
LUA;
    }

    /**
     * Broadcast to multiple channels using Lua script for efficiency.
     *
     * @param array<string> $channels Channel names
     * @param string $message JSON-encoded message
     * @return void
     */
    protected function broadcastToMultipleChannels(array $channels, string $message): void
    {
        $connection = $this->getRedisConnection();

        $args = array_merge([$message], $channels);

        Log::debug('RedisBroadcaster: Publishing via Lua script', [
            'channels' => $channels,
            'message_length' => strlen($message),
        ]);

        $result = $connection->eval(
            $this->getBroadcastMultipleChannelsScript(),
            $args,
            0,
        );

        Log::debug('RedisBroadcaster: Lua script result', ['result' => $result]);
    }

    /**
     * Get the Lua script for broadcasting to multiple channels.
     *
     * ARGV[1] - The payload (JSON message)
     * ARGV[2...] - The channel names
     *
     * @return string
     */
    protected function getBroadcastMultipleChannelsScript(): string
    {
        return <<<'LUA'
for i = 2, #ARGV do
  redis.call('publish', ARGV[i], ARGV[1])
end
LUA;
    }

    /**
     * Get the broadcaster name.
     *
     * @return string
     */
    public function getName(): string
    {
        return 'redis';
    }

    /**
     * Check if broadcaster supports the given channel type.
     *
     * @param string $channelType Channel type
     * @return bool
     */
    public function supportsChannelType(string $channelType): bool
    {
        return in_array($channelType, ['public', 'private', 'presence'], true);
    }

    /**
     * Get Redis connection.
     *
     * @return mixed Redis connection
     */
    protected function getRedisConnection(): mixed
    {
        $config = $this->getConfig();
        $redisConfig = $config['redis'] ?? [];

        $host = $redisConfig['host'] ?? '127.0.0.1';
        $port = $redisConfig['port'] ?? 6379;
        $password = $redisConfig['password'] ?? null;
        $database = $redisConfig['database'] ?? 0;

        $redis = new Redis();
        $redis->connect($host, $port);

        if ($password) {
            $redis->auth($password);
        }

        if ($database > 0) {
            $redis->select($database);
        }

        return $redis;
    }

    /**
     * Authenticate presence channel.
     *
     * A non-empty array callback result becomes the member payload,
     * matching the other drivers; boolean approval formats the member
     * payload from the authenticated user instead.
     *
     * @param string $channel Channel name
     * @param mixed $user Normalized user payload
     * @param mixed $result Channel callback result
     * @throws \Crustum\Broadcasting\Exception\BroadcastingException When the user is not authenticated
     * @return array{auth: bool, channel_data: array{id: int|string, user_info: array<string, mixed>}} Authentication result
     */
    protected function authenticatePresenceChannel(string $channel, mixed $user, mixed $result = null): array
    {
        if (!$user) {
            throw new BroadcastingException('User not authenticated for presence channel', 401);
        }

        $userData = $this->formatUserData($user);

        return [
            'auth' => true,
            'channel_data' => [
                'id' => $userData['id'],
                'user_info' => is_array($result) && $result !== [] ? $result : $userData['user_info'],
            ],
        ];
    }

    /**
     * Format payload for broadcasting.
     *
     * @param array<string, mixed> $payload Payload data
     * @return array<string, mixed> Formatted payload
     */
    protected function formatPayload(array $payload): array
    {
        return array_merge($payload, [
            'time_ms' => (int)(microtime(true) * 1000.0),
        ]);
    }

    /**
     * Publish message to Redis channel.
     *
     * @param string $channel Channel name
     * @param string $message Message to publish
     * @return void
     */
    protected function publishToChannel(string $channel, string $message): void
    {
        $this->redis->publish($channel, $message);
    }
}
