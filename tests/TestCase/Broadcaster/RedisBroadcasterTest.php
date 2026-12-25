<?php
declare(strict_types=1);

namespace Crustum\Broadcasting\Test\TestCase\Broadcaster;

use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\TestSuite\TestCase;
use Crustum\Broadcasting\Broadcaster\RedisBroadcaster;
use Crustum\Broadcasting\Exception\BroadcastingException;
use Crustum\Broadcasting\Exception\InvalidChannelException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Redis;

/**
 * RedisBroadcaster Test Case
 *
 * @package Crustum\Broadcasting\Test\TestCase\Broadcaster
 */
class RedisBroadcasterTest extends TestCase
{
    use VerifiesDoubles;

    /**
    /**
     * Test subject
     *
     * @var \Crustum\Broadcasting\Broadcaster\RedisBroadcaster
     */
    protected RedisBroadcaster $redisBroadcaster;

    /**
     * setUp method
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $config = [
            'connection' => 'default',
            'redis' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'password' => null,
                'database' => 0,
            ],
        ];

        $this->redisBroadcaster = new RedisBroadcaster($config);
    }

    /**
     * tearDown method
     *
     * @return void
     */
    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * Test constructor
     *
     * @return void
     */
    public function testConstructor(): void
    {
        $this->assertInstanceOf(RedisBroadcaster::class, $this->redisBroadcaster);
        $this->assertEquals('default', $this->redisBroadcaster->getConfig()['connection']);
    }

    /**
     * Test getName method
     *
     * @return void
     */
    public function testGetName(): void
    {
        $this->assertEquals('redis', $this->redisBroadcaster->getName());
    }

    /**
     * Test supportsChannelType method
     *
     * @return void
     */
    public function testSupportsChannelType(): void
    {
        $this->assertTrue($this->redisBroadcaster->supportsChannelType('public'));
        $this->assertTrue($this->redisBroadcaster->supportsChannelType('private'));
        $this->assertTrue($this->redisBroadcaster->supportsChannelType('presence'));
        $this->assertFalse($this->redisBroadcaster->supportsChannelType('invalid'));
    }

    /**
     * Test auth method with missing channel name
     *
     * @return void
     */
    public function testAuthWithMissingChannelName(): void
    {
        $request = new ServerRequest();
        $request = $request->withParsedBody([]);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('Missing channel name');

        $this->redisBroadcaster->auth($request);
    }

    /**
     * Test auth method with public channel
     *
     * @return void
     */
    public function testAuthWithPublicChannel(): void
    {
        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'test-channel']);

        $result = $this->redisBroadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertTrue($result['auth']);
    }

    /**
     * Test auth method with private channel
     *
     * @return void
     */
    public function testAuthWithPrivateChannel(): void
    {
        $this->redisBroadcaster->registerChannel('private-test', fn($user): true => true);

        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'private-test']);

        $result = $this->redisBroadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertTrue($result['auth']);
    }

    /**
     * Test auth method with presence channel
     *
     * @return void
     */
    public function testAuthWithPresenceChannel(): void
    {
        $this->redisBroadcaster->registerChannel('presence-test', fn($user): true => true);

        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'presence-test']);

        $result = $this->redisBroadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertArrayHasKey('channel_data', $result);
        $this->assertTrue($result['auth']);
    }

    /**
     * Test auth denies a private channel when the callback returns false
     *
     * @return void
     */
    public function testAuthDeniesPrivateChannelWhenCallbackReturnsFalse(): void
    {
        $this->redisBroadcaster->registerChannel('private-test', fn($user): bool => false);

        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'private-test']);

        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionMessage('Unauthorized access to channel [private-test].');

        $this->redisBroadcaster->auth($request);
    }

    /**
     * Test auth denies a guarded channel with no registered callback,
     * matching the other drivers: authentication alone is not authorization.
     *
     * @return void
     */
    public function testAuthDeniesPrivateChannelWithoutRegisteredCallback(): void
    {
        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'private-test']);

        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionMessage('Unauthorized access to channel [private-test].');

        $this->redisBroadcaster->auth($request);
    }

    /**
     * Test auth denies a presence channel when the callback returns false
     *
     * @return void
     */
    public function testAuthDeniesPresenceChannelWhenCallbackReturnsFalse(): void
    {
        $this->redisBroadcaster->registerChannel('presence-test', fn($user): bool => false);

        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'presence-test']);

        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionMessage('Unauthorized access to channel [presence-test].');

        $this->redisBroadcaster->auth($request);
    }

    /**
     * Test presence auth uses a callback array result as user_info
     *
     * @return void
     */
    public function testAuthPresenceUsesCallbackArrayAsUserInfo(): void
    {
        $this->redisBroadcaster->registerChannel(
            'presence-test',
            fn($user): array => ['id' => 1, 'name' => 'Callback Name', 'custom' => 'x'],
        );

        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'presence-test']);

        $result = $this->redisBroadcaster->auth($request);

        $this->assertTrue($result['auth']);
        $this->assertSame(1, $result['channel_data']['id']);
        $this->assertSame(
            ['id' => 1, 'name' => 'Callback Name', 'custom' => 'x'],
            $result['channel_data']['user_info'],
        );
    }

    /**
     * Test auth passes extracted channel parameters to the callback
     *
     * @return void
     */
    public function testAuthPassesChannelParametersToCallback(): void
    {
        $this->redisBroadcaster->registerChannel(
            'private-orders.{order}',
            fn($user, $order): bool => $order === '42',
        );

        $this->redisBroadcaster->registerUserResolver(fn($request): array => ['id' => 1, 'name' => 'Test User']);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'private-orders.42']);

        $result = $this->redisBroadcaster->auth($request);

        $this->assertTrue($result['auth']);
    }

    /**
     * Test auth with an entity user resolver on a presence channel
     *
     * @return void
     */
    public function testAuthWithEntityUserResolver(): void
    {
        $this->redisBroadcaster->registerChannel('presence-test', fn($user): true => true);

        $this->redisBroadcaster->registerUserResolver(
            fn($request): Entity => new Entity(['id' => 3, 'full_name' => 'Ada']),
        );

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'presence-test']);

        $result = $this->redisBroadcaster->auth($request);

        $this->assertTrue($result['auth']);
        $this->assertSame(3, $result['channel_data']['id']);
        $this->assertSame(['id' => 3, 'name' => 'Ada'], $result['channel_data']['user_info']);
    }

    /**
     * Test auth method with presence channel without user
     *
     * @return void
     */
    public function testAuthWithPresenceChannelWithoutUser(): void
    {
        $this->redisBroadcaster->registerChannel('presence-test', fn($user): true => true);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'presence-test']);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('User not authenticated for presence channel');

        $this->redisBroadcaster->auth($request);
    }

    /**
     * Test validAuthenticationResponse method
     *
     * @return void
     */
    public function testValidAuthenticationResponse(): void
    {
        $request = new ServerRequest();
        $result = ['auth' => true];

        $response = $this->redisBroadcaster->validAuthenticationResponse($request, $result);

        $this->assertEquals($result, $response);
    }

    /**
     * Test broadcast method
     *
     * @return void
     */
    public function testBroadcast(): void
    {
        $channels = ['test-channel'];
        $event = 'test-event';
        $payload = ['data' => 'test-data'];

        $this->redisBroadcaster->broadcast($channels, $event, $payload);

        // Method executed successfully without throwing exception
    }

    /**
     * Test broadcast method with empty channels
     *
     * @return void
     */
    public function testBroadcastWithEmptyChannels(): void
    {
        $channels = [];
        $event = 'test-event';
        $payload = ['data' => 'test-data'];

        $this->redisBroadcaster->broadcast($channels, $event, $payload);

        // Method executed successfully without throwing exception
    }

    /**
     * Test broadcast method with multiple channels
     *
     * @return void
     */
    public function testBroadcastWithMultipleChannels(): void
    {
        $channels = ['channel1', 'channel2', 'channel3'];
        $event = 'test-event';
        $payload = ['data' => 'test-data'];

        $this->redisBroadcaster->broadcast($channels, $event, $payload);

        // Method executed successfully without throwing exception
    }

    /**
     * Test broadcast method with socket payload
     *
     * @return void
     */
    public function testBroadcastWithSocketPayload(): void
    {
        $channels = ['test-channel'];
        $event = 'test-event';
        $payload = ['data' => 'test-data', 'socket' => 'test-socket-id'];

        $this->redisBroadcaster->broadcast($channels, $event, $payload);

        // Method executed successfully without throwing exception
    }

    /**
     * Test bulkBroadcast publishes channel/message pairs via one Lua eval
     *
     * @return void
     */
    public function testBulkBroadcastUsesPersonalizedLuaScript(): void
    {
        $redis = Double::for(Redis::class);
        $redis->expects('eval')
            ->with(
                Argument::satisfies(fn($script): bool => is_string($script) && str_contains($script, 'ARGV[i + 1]')),
                Argument::satisfies(fn($args): bool => is_array($args) && count($args) === 4
                    && $args[0] === 'user.1'
                    && $args[2] === 'user.2'
                    && is_string($args[1])
                    && is_string($args[3])
                    && str_contains($args[1], 'Notify')
                    && str_contains($args[3], 'Notify')),
                0,
            );

        $broadcaster = new TestableRedisBroadcaster([
            'connection' => 'default',
            'redis' => [
                'host' => '127.0.0.1',
                'port' => 6379,
            ],
        ], $redis);

        $broadcaster->bulkBroadcast([
            [
                'channel' => 'user.1',
                'event' => 'Notify',
                'data' => ['id' => 1],
            ],
            [
                'channel' => 'user.2',
                'event' => 'Notify',
                'data' => ['id' => 2],
            ],
        ]);
    }

    /**
     * Test bulkBroadcast chunks personalized Lua evals
     *
     * @return void
     */
    public function testBulkBroadcastChunksEvalCalls(): void
    {
        $redis = Double::for(Redis::class);
        $redis->expects('eval')
            ->times(2)
            ->returns(1);

        $broadcaster = new TestableRedisBroadcaster([
            'connection' => 'default',
            'bulk' => [
                'max_batch_size' => 2,
            ],
            'redis' => [
                'host' => '127.0.0.1',
                'port' => 6379,
            ],
        ], $redis);

        $broadcasts = [];
        for ($i = 0; $i < 3; $i++) {
            $broadcasts[] = [
                'channel' => 'user.' . $i,
                'event' => 'Notify',
                'data' => ['i' => $i],
            ];
        }

        $broadcaster->bulkBroadcast($broadcasts, 2);
    }

    /**
     * Test bulkBroadcast is a no-op for an empty list
     *
     * @return void
     */
    public function testBulkBroadcastWithEmptyList(): void
    {
        $redis = Double::for(Redis::class);
        $redis->expects('eval')->never();

        $broadcaster = new TestableRedisBroadcaster([
            'connection' => 'default',
            'redis' => [
                'host' => '127.0.0.1',
                'port' => 6379,
            ],
        ], $redis);
        $broadcaster->bulkBroadcast([]);
    }
}
