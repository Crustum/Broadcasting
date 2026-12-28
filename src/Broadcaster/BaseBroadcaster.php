<?php
declare(strict_types=1);

namespace Crustum\Broadcasting\Broadcaster;

use ArrayAccess;
use Authentication\IdentityInterface;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Http\ServerRequest;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Utility\Inflector;
use Closure;
use Crustum\Broadcasting\Channel\ChannelInterface;
use Crustum\Broadcasting\Event\BroadcastableInterface;
use Crustum\Broadcasting\Event\ConditionalInterface;
use Crustum\Broadcasting\Exception\BroadcastingException;
use Crustum\Broadcasting\Exception\InvalidChannelException;
use Exception;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Base Broadcaster
 *
 * Abstract base class providing common broadcasting functionality.
 * Handles channel authentication, user resolution, and parameter binding.
 *
 * @package Crustum\Broadcasting\Broadcaster
 */
abstract class BaseBroadcaster implements BroadcasterInterface
{
    use LocatorAwareTrait;

    /**
     * The callback to resolve the authenticated user information.
     *
     * @var \Closure|null
     */
    protected ?Closure $authenticatedUserCallback = null;

    /**
     * The registered channel authenticators.
     *
     * @var array<string, callable|string>
     */
    protected array $channels = [];

    /**
     * The registered channel options.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $channelOptions = [];

    /**
     * Broadcaster configuration.
     *
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * Constructor.
     *
     * @param array<string, mixed> $config Broadcaster configuration
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    /**
     * Resolve the authenticated user payload for the incoming connection request.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @return array{id: string|int, name?: string, email?: string, roles?: array<string>, permissions?: array<string>}|null User payload or null if not authenticated
     */
    public function resolveAuthenticatedUser(ServerRequestInterface $request): ?array
    {
        $user = $this->retrieveUserFromRequest($request, '');
        if ($user === null) {
            return null;
        }

        return $this->authenticatedUserToArray($user);
    }

    /**
     * Convert a normalized user payload to the user-auth response shape.
     *
     * The registered resolver may return an entity, an `ArrayAccess`
     * payload, or a plain array; user authentication always answers with
     * an array carrying the broadcasting identifier (an entity broadcast
     * identifier wins over the raw `id` field) plus the name, email,
     * roles, and permissions when the payload provides them. Payloads
     * without a usable identifier resolve to null.
     *
     * @param \Cake\Datasource\EntityInterface|\ArrayAccess<string, mixed>|array<string, mixed> $user Normalized user payload
     * @return array{id: string|int, name?: string, email?: string, roles?: array<string>, permissions?: array<string>}|null User authentication payload or null when unusable
     */
    protected function authenticatedUserToArray(EntityInterface|ArrayAccess|array $user): ?array
    {
        $id = $this->extractUserIdCandidate($user);
        if (!$this->isUsableUserId($id)) {
            return null;
        }

        $payload = ['id' => is_string($id) || is_int($id) ? $id : (string)$id];

        $name = $this->userFieldValue($user, 'name')
            ?? $this->userFieldValue($user, 'full_name')
            ?? $this->userFieldValue($user, 'username');
        if (is_string($name) && $name !== '') {
            $payload['name'] = $name;
        }

        $email = $this->userFieldValue($user, 'email');
        if (is_string($email) && $email !== '') {
            $payload['email'] = $email;
        }

        foreach (['roles', 'permissions'] as $key) {
            $value = $this->userFieldValue($user, $key);
            if (is_array($value)) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    /**
     * Read a field from a normalized user payload.
     *
     * Entities read through `get()`, array and `ArrayAccess` payloads
     * through offset access; missing fields resolve to null.
     *
     * @param \Cake\Datasource\EntityInterface|\ArrayAccess<string, mixed>|array<string, mixed> $user Normalized user payload
     * @param string $key Field name
     * @return mixed Field value or null when absent
     */
    protected function userFieldValue(EntityInterface|ArrayAccess|array $user, string $key): mixed
    {
        if ($user instanceof EntityInterface) {
            return $user->get($key);
        }

        return $user[$key] ?? null;
    }

    /**
     * Resolve authenticated user for user authentication.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @return array{id: string|int, name?: string, email?: string, roles?: array<string>, permissions?: array<string>}|null User authentication data or null if not authenticated
     */
    public function resolveUserAuth(ServerRequestInterface $request): ?array
    {
        return $this->resolveAuthenticatedUser($request);
    }

    /**
     * Register the user retrieval callback used to authenticate connections.
     *
     * @param \Closure $callback User resolution callback
     * @return $this
     */
    public function registerUserResolver(Closure $callback): static
    {
        $this->authenticatedUserCallback = $callback;

        return $this;
    }

    /**
     * Register a channel authenticator.
     *
     * @param string $channel Channel pattern
     * @param callable|string $callback Authentication callback
     * @param array<string, mixed> $options Channel options
     * @return $this
     */
    public function registerChannel(string $channel, callable|string $callback, array $options = []): static
    {
        $this->channels[$channel] = $callback;
        $this->channelOptions[$channel] = $options;

        return $this;
    }

    /**
     * Get all registered channels.
     *
     * @return array<string, callable|string>
     */
    public function getRegisteredChannels(): array
    {
        return $this->channels;
    }

    /**
     * Get options for a specific channel.
     *
     * @param string $channel Channel name
     * @return array{auth?: callable|string, guards?: array<string>, middleware?: array<string>, prefix?: string, domain?: string}
     */
    public function getChannelOptions(string $channel): array
    {
        foreach ($this->channelOptions as $pattern => $options) {
            if ($this->channelNameMatchesPattern($channel, $pattern)) {
                return $options;
            }
        }

        return [];
    }

    /**
     * Set broadcaster configuration.
     *
     * @param array<string, mixed> $config Configuration array
     * @return void
     */
    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    /**
     * Get broadcaster configuration.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Check if broadcaster supports the given channel type.
     *
     * @param string $channelType Channel type
     * @return bool
     */
    public function supportsChannelType(string $channelType): bool
    {
        return true;
    }

    /**
     * Verify that a user can access a channel.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @param string $channel Channel name
     * @return mixed Authentication result
     * @throws \Crustum\Broadcasting\Exception\InvalidChannelException
     */
    protected function verifyUserCanAccessChannel(ServerRequestInterface $request, string $channel): mixed
    {
        foreach ($this->channels as $pattern => $callback) {
            if (!$this->channelNameMatchesPattern($channel, $pattern)) {
                continue;
            }

            $user = $this->retrieveUserFromRequest($request, $channel);

            if (is_string($callback) && class_exists($callback)) {
                $channelHandler = new $callback();
                if ($channelHandler instanceof ChannelInterface) {
                    $model = $this->resolveModelFromChannel($pattern, $channel);
                    $result = $channelHandler->join($user, $model);
                } else {
                    throw new Exception("Channel class {$callback} must implement ChannelInterface");
                }
            } else {
                $handler = $this->normalizeChannelHandlerToCallable($callback);
                $channelKeys = $this->extractChannelKeys($pattern, $channel);

                $parameters = [];
                foreach ($channelKeys as $key => $value) {
                    if (!is_numeric($key)) {
                        $parameters[] = $value;
                    }
                }

                $result = $handler($user, ...$parameters);
            }

            if ($result === false) {
                throw InvalidChannelException::unauthorized($channel);
            }

            if ($result) {
                return $this->validAuthenticationResponse($request, $result);
            }
        }

        throw InvalidChannelException::unauthorized($channel);
    }

    /**
     * Resolve model entity from channel pattern and name.
     *
     * @param string $pattern Channel pattern (e.g., 'orders.{order}')
     * @param string $channel Channel name (e.g., 'orders.123')
     * @return \Cake\Datasource\EntityInterface Resolved model entity
     * @throws \Crustum\Broadcasting\Exception\BroadcastingException When the pattern declares no model parameter
     */
    protected function resolveModelFromChannel(string $pattern, string $channel): EntityInterface
    {
        $channelKeys = $this->extractChannelKeys($pattern, $channel);

        foreach ($channelKeys as $key => $value) {
            if (!is_numeric($key) && $key !== 'user') {
                return $this->resolveEntityFromKey($key, $value);
            }
        }

        throw new BroadcastingException("Channel class requires a model parameter in pattern (e.g., 'orders.{order}'), but pattern '{$pattern}' has none. Use closures for simple channels without parameters.", 400);
    }

    /**
     * Resolve entity from parameter key and value.
     *
     * @param string $key Parameter key (e.g., 'order', 'post')
     * @param string $value Parameter value (e.g., '123')
     * @return \Cake\Datasource\EntityInterface Resolved entity
     * @throws \Exception
     */
    protected function resolveEntityFromKey(string $key, string $value): EntityInterface
    {
        $tableName = Inflector::camelize(Inflector::tableize($key));

        try {
            $table = $this->getTableLocator()->get($tableName);

            return $table->get($value);
        } catch (Exception $exception) {
            throw new Exception("Failed to resolve {$key} with value {$value}: " . $exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * Extract channel keys from channel name using pattern.
     *
     * @param string $pattern Channel pattern
     * @param string $channel Channel name
     * @return array<string> Extracted keys
     */
    protected function extractChannelKeys(string $pattern, string $channel): array
    {
        preg_match('/^' . preg_replace('/\{(.*?)\}/', '(?<$1>[^\.]+)', $pattern) . '/', $channel, $keys);

        return $keys;
    }

    /**
     * Normalize channel handler to callable.
     *
     * @param mixed $callback Channel handler
     * @return callable Normalized callable
     */
    protected function normalizeChannelHandlerToCallable(mixed $callback): callable
    {
        if (is_callable($callback)) {
            return $callback;
        }

        return function (...$args) use ($callback): bool|array {
            if (!class_exists($callback)) {
                throw new Exception("Class {$callback} not found");
            }

            $instance = new $callback();

            if (!$instance instanceof ChannelInterface) {
                throw new Exception("Class {$callback} must implement ChannelInterface");
            }

            return $instance->join(...$args);
        };
    }

    /**
     * Retrieve user from request.
     *
     * A user resolver registered via `registerUserResolver()` takes
     * precedence; the request identity attribute is the fallback when no
     * resolver is registered or the resolver resolves to no usable user.
     * Both sources are normalized through `normalizeChannelUser()`, so
     * channel callbacks and driver presence/user authentication always
     * see the same user.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @param string $channel Channel name
     * @return mixed Normalized user or null
     */
    protected function retrieveUserFromRequest(
        ServerRequestInterface $request,
        string $channel,
    ): mixed {
        if ($this->authenticatedUserCallback instanceof Closure) {
            $user = $this->normalizeChannelUser(($this->authenticatedUserCallback)($request));
            if ($user !== null) {
                return $user;
            }
        }

        if ($request instanceof ServerRequest) {
            return $this->normalizeChannelUser($this->retrieveUserFromCakeRequest($request));
        }

        return null;
    }

    /**
     * Retrieve user from CakePHP request.
     *
     * @param \Cake\Http\ServerRequest $request CakePHP request
     * @return mixed User instance or null
     */
    protected function retrieveUserFromCakeRequest(ServerRequest $request): mixed
    {
        $identity = $request->getAttribute('identity');

        if (
            $identity instanceof IdentityInterface
            || (is_object($identity)
            && method_exists($identity, 'getOriginalData'))
        ) {
            return $identity->getOriginalData();
        }

        if ($identity instanceof EntityInterface || $identity instanceof ArrayAccess || is_array($identity)) {
            return $identity;
        }

        return null;
    }

    /**
     * Normalize a resolved user payload for channel authorization.
     *
     * Identity wrappers unwrap to their original data. Only entity,
     * `ArrayAccess`, and array payloads carrying a scalar non-empty
     * `id` (or, for entities, a scalar non-empty broadcast identifier)
     * count as a user; anything else is treated as no user so callers
     * fall back or deny instead of warning on a missing `id` or
     * minting grants for an empty identity.
     *
     * @param mixed $user Resolved user payload
     * @return \Cake\Datasource\EntityInterface|\ArrayAccess<string, mixed>|array<string, mixed>|null Normalized user or null
     */
    protected function normalizeChannelUser(mixed $user): EntityInterface|ArrayAccess|array|null
    {
        while ($user instanceof IdentityInterface) {
            $user = $user->getOriginalData();
        }

        if ($user instanceof EntityInterface || is_array($user) || $user instanceof ArrayAccess) {
            return $this->isUsableUserId($this->extractUserIdCandidate($user)) ? $user : null;
        }

        return null;
    }

    /**
     * Extract the raw candidate identifier from a user payload.
     *
     * An entity broadcast identifier wins when usable; entities
     * otherwise read `id` via `get()`, while array and `ArrayAccess`
     * payloads use the `$user['id']` offset access `formatUserData()`
     * uses. Callers gate the result through `isUsableUserId()`.
     *
     * @param mixed $user User payload
     * @return mixed Raw candidate identifier or null
     */
    protected function extractUserIdCandidate(mixed $user): mixed
    {
        if ($user instanceof EntityInterface && method_exists($user, 'getBroadcastIdentifier')) {
            $identifier = $user->getBroadcastIdentifier();
            if ($this->isUsableUserId($identifier)) {
                return $identifier;
            }
        }

        if ($user instanceof EntityInterface) {
            return $user->get('id');
        }

        if (is_array($user) || $user instanceof ArrayAccess) {
            return $user['id'] ?? null;
        }

        return null;
    }

    /**
     * Whether a value can serve as a broadcasting user identifier.
     *
     * @param mixed $id Candidate identifier
     * @return bool True for a scalar, non-boolean, non-empty identifier
     */
    protected function isUsableUserId(mixed $id): bool
    {
        return is_scalar($id) && !is_bool($id) && (string)$id !== '';
    }

    /**
     * Check if channel name matches pattern.
     *
     * @param string $channel Channel name
     * @param string $pattern Channel pattern
     * @return bool True if matches
     */
    protected function channelNameMatchesPattern(string $channel, string $pattern): bool
    {
        $pattern = str_replace('.', '\.', $pattern);
        $regex = '/^' . preg_replace('/\{(.*?)\}/', '([^\.]+)', $pattern) . '$/';

        return preg_match($regex, $channel) === 1;
    }

    /**
     * Format channels array into strings.
     *
     * @param array<string> $channels Channel instances
     * @return array<string> String channel names
     */
    protected function formatChannels(array $channels): array
    {
        return array_map(fn($channel): string => (string)$channel, $channels);
    }

    /**
     * Broadcast multiple personalized messages.
     *
     * Default implementation loops single `broadcast()` calls so Log, Null,
     * Redis, and test drivers work without a special batch path.
     *
     * @param array<mixed> $broadcasts Event objects or flat broadcast specs
     * @param int $chunkSize Max items per driver batch (unused by default loop)
     * @return void
     */
    public function bulkBroadcast(array $broadcasts, int $chunkSize = 100): void
    {
        $normalized = $this->normalizeBulkBroadcasts($broadcasts);

        foreach ($normalized as $item) {
            $payload = $item['data'];
            if ($item['socket'] !== null) {
                $payload['socket'] = $item['socket'];
            }

            $this->broadcast([$item['channel']], $item['event'], $payload);
        }
    }

    /**
     * Normalize bulk broadcasts to flat specs.
     *
     * Expands multi-channel events and skips conditional events that
     * return false from `broadcastWhen()`.
     *
     * @param array<mixed> $broadcasts Event objects or flat broadcast specs
     * @return list<array{channel: string, event: string, data: array<string, mixed>, socket: string|null}>
     */
    public function normalizeBulkBroadcasts(array $broadcasts): array
    {
        $normalized = [];

        foreach ($broadcasts as $broadcast) {
            if ($broadcast instanceof BroadcastableInterface) {
                foreach ($this->eventToBulkItems($broadcast) as $item) {
                    $normalized[] = $item;
                }

                continue;
            }

            if (!is_array($broadcast)) {
                throw new BroadcastingException(
                    'Bulk broadcast items must be BroadcastableInterface instances or arrays.',
                    500,
                );
            }

            $normalized[] = $this->normalizeFlatBulkItem($broadcast);
        }

        return $normalized;
    }

    /**
     * Convert a broadcastable event into one flat item per channel.
     *
     * @param \Crustum\Broadcasting\Event\BroadcastableInterface $event Event object
     * @return list<array{channel: string, event: string, data: array<string, mixed>, socket: string|null}>
     */
    protected function eventToBulkItems(BroadcastableInterface $event): array
    {
        if ($event instanceof ConditionalInterface && !$event->broadcastWhen()) {
            return [];
        }

        $channels = $event->broadcastChannel();
        $channelArray = is_array($channels) ? $channels : [$channels];
        $eventName = $event->broadcastEvent();
        $data = $event->broadcastData() ?? [];
        $socket = $event->broadcastSocket();

        $results = [];
        foreach ($channelArray as $channel) {
            $results[] = [
                'channel' => $channel->getName(),
                'event' => $eventName,
                'data' => $data,
                'socket' => $socket,
            ];
        }

        return $results;
    }

    /**
     * Normalize a flat bulk broadcast array.
     *
     * @param array<string, mixed> $broadcast Flat broadcast spec
     * @return array{channel: string, event: string, data: array<string, mixed>, socket: string|null}
     */
    protected function normalizeFlatBulkItem(array $broadcast): array
    {
        if (!isset($broadcast['channel'], $broadcast['event'])) {
            throw new BroadcastingException(
                'Flat bulk broadcast items require channel and event keys.',
                500,
            );
        }

        $data = $broadcast['data'] ?? [];
        if (!is_array($data)) {
            throw new BroadcastingException(
                'Flat bulk broadcast data must be an array when provided.',
                500,
            );
        }

        $socket = $broadcast['socket'] ?? null;
        if ($socket !== null && !is_string($socket)) {
            throw new BroadcastingException(
                'Flat bulk broadcast socket must be a string or null.',
                500,
            );
        }

        return [
            'channel' => (string)$broadcast['channel'],
            'event' => (string)$broadcast['event'],
            'data' => $data,
            'socket' => $socket,
        ];
    }

    /**
     * Get channel name from request.
     *
     * Non-string `channel_name` values (for example arrays from crafted
     * request bodies) resolve to null; callers that must reject them with a
     * dedicated error (e.g. Pusher `auth()` with a 403) should inspect
     * `getRawChannelNameFromRequest()` first.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @return string|null
     */
    protected function getChannelNameFromRequest(ServerRequestInterface $request): ?string
    {
        $value = $this->getRawChannelNameFromRequest($request);

        return is_string($value) ? $value : null;
    }

    /**
     * Get the raw channel_name value from the request body without type coercion.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @return mixed Raw `channel_name` value or null when absent
     */
    protected function getRawChannelNameFromRequest(ServerRequestInterface $request): mixed
    {
        $body = $request->getParsedBody();

        if (!is_array($body)) {
            return null;
        }

        return $body['channel_name'] ?? null;
    }

    /**
     * Format user data for presence channels.
     *
     * @param \Cake\Datasource\EntityInterface|\ArrayAccess<string, mixed>|array{id: string|int, username?: string, full_name?: string}|array<string, mixed> $user User data
     * @return array{id: string|int, user_info: array{id: string|int, name: string}} Formatted user data
     */
    protected function formatUserData(EntityInterface|ArrayAccess|array $user): array
    {
        $id = $this->extractUserIdCandidate($user);
        if (!$this->isUsableUserId($id)) {
            $id = $user['id'] ?? null;
        }

        return [
            'id' => $id,
            'user_info' => [
                'id' => $id,
                'name' => $user['full_name'] ?? $user['username'] ?? $user['name'] ?? 'User',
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
     * Validate and format authentication response.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @param mixed $result Authentication result
     * @return mixed Formatted authentication response
     */
    public function validAuthenticationResponse(ServerRequestInterface $request, mixed $result): mixed
    {
        return $result;
    }

    /**
     * Set the registered channel authenticators.
     *
     * @param array<string, callable|string> $channels
     * @return void
     */
    public function setChannelCallbacks(array $channels): void
    {
        $this->channels = $channels;
    }

    /**
     * Set the registered channel options.
     *
     * @param array<string, array<string, mixed>> $options
     * @return void
     */
    public function setChannelOptions(array $options): void
    {
        $this->channelOptions = $options;
    }

    /**
     * Log broadcast message if logging is enabled
     *
     * @param array<string> $channels Channel names
     * @param string $event Event name
     * @param array<string, mixed> $payload Message payload
     * @return void
     */
    protected function logBroadcast(array $channels, string $event, array $payload = []): void
    {
        $logConfig = Configure::read('Broadcasting.log');
        if (empty($logConfig['enabled'])) {
            return;
        }

        $logData = [
            'timestamp' => date('Y-m-d H:i:s'),
            'connection' => $this->getName(),
            'channels' => $channels,
            'event' => $event,
            'payload' => $payload,
        ];

        Log::write('info', (string)json_encode($logData), ['scope' => ['broadcasting']]);
    }
}
