<?php
declare(strict_types=1);

namespace Crustum\Broadcasting\Test\TestCase\Broadcaster;

use Authentication\Identity;
use Cake\Datasource\EntityInterface;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\TestSuite\TestCase;
use Crustum\Broadcasting\Broadcaster\PusherBroadcaster;
use Crustum\Broadcasting\Channel\Channel;
use Crustum\Broadcasting\Channel\EncryptedPrivateChannel;
use Crustum\Broadcasting\Channel\PresenceChannel;
use Crustum\Broadcasting\Channel\PrivateChannel;
use Crustum\Broadcasting\Exception\BroadcastingException;
use Crustum\Broadcasting\Exception\InvalidChannelException;
use Exception;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Pusher\Pusher;
use ReflectionClass;
use ReflectionMethod;
use TestApp\Broadcasting\InvalidChannel;
use TestApp\Broadcasting\TestOrderChannel;
use TestApp\Broadcasting\TestPresenceChannel;
use TestApp\Broadcasting\UnauthorizedChannel;

/**
 * PusherBroadcaster Test
 *
 * Tests for the PusherBroadcaster class functionality.
 */
class PusherBroadcasterTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'plugin.Crustum/Broadcasting.Orders',
        'plugin.Crustum/Broadcasting.Rooms',
    ];

    /**
     * Create Pusher stub.
     *
     * @return \Pusher\Pusher
     */
    protected function createPusherStub(): Pusher
    {
        return Double::for(Pusher::class);
    }

    /**
     * Create Pusher mock for method configuration.
     *
     * @return \Pusher\Pusher&DoubleInterface
     */
    protected function createPusherMock(): Pusher&DoubleInterface
    {
        return Double::for(Pusher::class);
    }

    /**
     * Create PusherBroadcaster with injected Pusher stub.
     *
     * @param array<string, mixed> $config Configuration array
     * @param \Pusher\Pusher|null $pusher Pusher client stub
     * @return \Crustum\Broadcasting\Broadcaster\PusherBroadcaster
     */
    protected function createPusherBroadcasterWithStub(array $config, ?Pusher $pusher = null): PusherBroadcaster
    {
        $pusher ??= $this->createPusherStub();
        $broadcaster = new TestablePusherBroadcaster($config);

        $reflection = new ReflectionClass($broadcaster);
        $pusherClientProperty = $reflection->getProperty('pusherClient');
        $pusherClientProperty->setValue($broadcaster, $pusher);

        return $broadcaster;
    }

    /**
     * Create PusherBroadcaster with a passthru double for method stubbing.
     *
     * Unconfigured methods run for real. `$methodsToStub` is retained for
     * signature compatibility and documents which methods the test configures.
     *
     * @param array<string, mixed> $config Configuration array
     * @param list<non-empty-string> $methodsToStub Methods the test stubs
     * @param \Pusher\Pusher|null $pusher Pusher client stub
     * @return \Crustum\Broadcasting\Test\TestCase\Broadcaster\TestablePusherBroadcaster&DoubleInterface
     */
    protected function createPusherBroadcasterWithMock(array $config, array $methodsToStub, ?Pusher $pusher = null): TestablePusherBroadcaster&DoubleInterface
    {
        $pusher ??= $this->createPusherStub();

        $broadcaster = Double::for(TestablePusherBroadcaster::class);
        $broadcaster->passthru(new TestablePusherBroadcaster($config));

        $reflection = new ReflectionClass($broadcaster);
        $pusherClientProperty = $reflection->getProperty('pusherClient');
        $pusherClientProperty->setValue($broadcaster, $pusher);

        return $broadcaster;
    }

    /**
     * Test constructor with valid configuration
     *
     * @return void
     */
    public function testConstructor(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'options' => [
                'cluster' => 'test-cluster',
                'useTLS' => true,
            ],
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $this->assertInstanceOf(PusherBroadcaster::class, $broadcaster);
        $this->assertEquals('test-app-id', $broadcaster->getConfig()['app_id']);
        $this->assertEquals('test-key', $broadcaster->getConfig()['key']);
        $this->assertEquals('test-secret', $broadcaster->getConfig()['secret']);
        $this->assertEquals('test-cluster', $broadcaster->getConfig()['options']['cluster']);
    }

    /**
     * Test constructor with missing required configuration
     *
     * @return void
     */
    public function testConstructorWithMissingConfig(): void
    {
        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage("Pusher configuration 'key' is required.");

        new PusherBroadcaster(['app_id' => 'test']);
    }

    /**
     * Test getName method
     *
     * @return void
     */
    public function testGetName(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $this->assertEquals('pusher', $broadcaster->getName());
    }

    /**
     * Test supportsChannelType method
     *
     * @return void
     */
    public function testSupportsChannelType(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $this->assertTrue($broadcaster->supportsChannelType('public'));
        $this->assertTrue($broadcaster->supportsChannelType('private'));
        $this->assertTrue($broadcaster->supportsChannelType('presence'));
        $this->assertFalse($broadcaster->supportsChannelType('invalid'));
        $this->assertFalse($broadcaster->supportsChannelType(''));
    }

    /**
     * Test auth method with missing channel name
     *
     * @return void
     */
    public function testAuthWithMissingChannelName(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['socket_id' => 'test-socket-id']);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('Missing required parameters: channel_name');

        $broadcaster->auth($request);
    }

    /**
     * Test auth method with missing socket ID
     *
     * @return void
     */
    public function testAuthWithMissingSocketId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody(['channel_name' => 'test-channel']);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('Missing required parameters: socket_id');

        $broadcaster->auth($request);
    }

    /**
     * Test auth method with invalid channel
     *
     * @return void
     */
    public function testAuthWithInvalidChannel(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'invalid-channel',
            'socket_id' => 'test-socket-id',
        ]);

        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionMessage('Unauthorized access to channel [invalid-channel].');

        $broadcaster->auth($request);
    }

    /**
     * Test auth method with private channel
     *
     * @return void
     */
    public function testAuthWithPrivateChannel(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('private-test', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        // Register the channel first
        $broadcaster->registerChannel('private-test', fn($user): true => true);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'private-test',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertEquals('test-key:test-signature', $result['auth']);
    }

    /**
     * Test auth method with presence channel
     *
     * @return void
     */
    public function testAuthWithPresenceChannel(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->with('presence-test', '123.456', '1', Argument::any())
            ->returns('{"auth":"test-key:test-signature","channel_data":"{\"user_info\":{\"id\":1,\"name\":\"Test User\"}}"}');

        $mockEntity = Double::for(EntityInterface::class);
        $mockEntity->allows('get')->with('id')->returns(1);
        $mockEntity->allows('get')->with('full_name')->returns('Test User');
        $mockEntity->allows('get')->with('username')->returns('testuser');
        // ArrayAccess::offsetExists() carries only a tentative bool return,
        // which Double cannot infer a safe default for — stub the PHPUnit
        // `createStub` equivalent (false) explicitly.
        $mockEntity->allows('offsetExists')->returns(false);

        $broadcaster = $this->createPusherBroadcasterWithMock($config, ['resolveUserFromRequest'], $pusher);
        $broadcaster->expects('resolveUserFromRequest')
            ->times(minimum: 1)
            ->returns($mockEntity);

        $broadcaster->setChannelCallbacks(['presence-test' => fn($user): true => true]);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'presence-test',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertEquals('test-key:test-signature', $result['auth']);
        $this->assertArrayHasKey('channel_data', $result);
    }

    /**
     * Test auth method with presence channel without user
     *
     * @return void
     */
    public function testAuthWithPresenceChannelWithoutUser(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $broadcaster->registerChannel('presence-test', fn($user): true => true);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'presence-test',
            'socket_id' => 'test-socket-id',
        ]);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('User not authenticated for presence channel');

        $broadcaster->auth($request);
    }

    /**
     * Test validAuthenticationResponse method
     *
     * @return void
     */
    public function testValidAuthenticationResponse(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('private-test', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'private-test',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->validAuthenticationResponse($request, []);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertEquals('test-key:test-signature', $result['auth']);
    }

    /**
     * Test broadcast method with valid channels
     *
     * @return void
     */
    public function testBroadcast(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->returns((object)['status' => 200]);

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $channels = ['test-channel'];
        $event = 'test-event';
        $payload = ['data' => 'test-data'];

        $broadcaster->broadcast($channels, $event, $payload);
    }

    /**
     * Test broadcast method with empty channels
     *
     * @return void
     */
    public function testBroadcastWithEmptyChannels(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')->never();

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $channels = [];
        $event = 'test-event';
        $payload = ['data' => 'test-data'];

        $broadcaster->broadcast($channels, $event, $payload);
    }

    /**
     * Test broadcast method with multiple channels
     *
     * @return void
     */
    public function testBroadcastWithMultipleChannels(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->returns((object)['status' => 200]);

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $channels = ['channel1', 'channel2', 'channel3'];
        $event = 'multi-channel-event';
        $payload = ['message' => 'Hello World', 'timestamp' => time()];

        $broadcaster->broadcast($channels, $event, $payload);
    }

    /**
     * Test encrypted channels are triggered one channel at a time.
     *
     * The Pusher SDK encrypts `private-encrypted-` channels per call, so they
     * cannot share a multi-channel `trigger()` with plain channels.
     *
     * @return void
     */
    public function testBroadcastTriggersEncryptedChannelsSeparately(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $triggerCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->times(3)
            ->resolves(function (mixed ...$args) use (&$triggerCalls): object {
                $triggerCalls[] = $args[0];

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $broadcaster->broadcast(
            ['private-a', 'private-encrypted-c', 'b', 'private-encrypted-d'],
            'test-event',
            ['foo' => 'bar'],
        );

        $this->assertSame([['private-a', 'b'], ['private-encrypted-c'], ['private-encrypted-d']], $triggerCalls);
    }

    /**
     * Test auth rejects a non-string channel name with a 403.
     *
     * @return void
     */
    public function testAuthRejectsArrayChannelName(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => ['private-test'],
            'socket_id' => 'test-socket-id',
        ]);

        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionCode(403);

        $broadcaster->auth($request);
    }

    /**
     * Test broadcast method with complex payload
     *
     * @return void
     */
    public function testBroadcastWithComplexPayload(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->returns((object)['status' => 200]);

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $channels = ['complex-channel'];
        $event = 'complex-event';
        $payload = [
            'user' => ['id' => 123, 'name' => 'Test User'],
            'data' => ['nested' => ['value' => 'test']],
            'metadata' => ['tags' => ['important', 'urgent']],
        ];

        $broadcaster->broadcast($channels, $event, $payload);
    }

    /**
     * Test getClient method
     *
     * @return void
     */
    public function testGetClient(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $client = $broadcaster->getClient();
        $this->assertInstanceOf(Pusher::class, $client);
    }

    /**
     * Test auth with class-based channel that implements ChannelInterface
     *
     * @return void
     */
    public function testAuthWithChannelClass(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('orders.123', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $mockUser = Double::for(EntityInterface::class);
        $mockUser->allows('get')->with('id')->returns(1);
        $mockUser->allows('get')->with('name')->returns('Test User');

        $broadcaster = $this->createPusherBroadcasterWithMock(
            $config,
            ['retrieveUserFromCakeRequest', 'getTableLocator'],
            $pusher,
        );

        $broadcaster->expects('retrieveUserFromCakeRequest')
            ->returns($mockUser);

        $broadcaster->expects('getTableLocator')
            ->returns($this->getTableLocator());

        $broadcaster->registerChannel('orders.{order}', TestOrderChannel::class);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'orders.123',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertEquals('test-key:test-signature', $result['auth']);
    }

    /**
     * Test auth with class-based presence channel returning user data array
     *
     * @return void
     */
    public function testAuthWithChannelClassPresence(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->with('presence-rooms.456', '123.456', '1', Argument::any())
            ->returns('{"auth":"test-key:test-signature","channel_data":"{\"user_info\":{\"id\":1,\"name\":\"Test User\",\"email\":\"test@example.com\"}}"}');

        $mockUser = Double::for(EntityInterface::class);
        $mockUser->allows('get')->resolves(fn(mixed ...$args): int|string|null => match ($args[0] ?? null) {
            'id' => 1,
            'name' => 'Test User',
            'email' => 'test@example.com',
            default => null,
        });
        // ArrayAccess::offsetExists() carries only a tentative bool return,
        // which Double cannot infer a safe default for — stub the PHPUnit
        // `createStub` equivalent (false) explicitly.
        $mockUser->allows('offsetExists')->returns(false);

        $mockRoom = Double::for(EntityInterface::class);
        $mockRoom->allows('get')->with('id')->returns(456);
        $mockRoom->allows('get')->with('user_id')->returns(1);

        $broadcaster = $this->createPusherBroadcasterWithMock(
            $config,
            ['retrieveUserFromCakeRequest', 'resolveEntityFromKey'],
            $pusher,
        );

        $broadcaster->expects('retrieveUserFromCakeRequest')
            ->times(2)
            ->returns($mockUser);

        $broadcaster->expects('resolveEntityFromKey')
            ->with('room', '456')
            ->returns($mockRoom);

        $broadcaster->registerChannel('presence-rooms.{room}', TestPresenceChannel::class);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'presence-rooms.456',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertArrayHasKey('channel_data', $result);
    }

    /**
     * Test auth with class that doesn't implement ChannelInterface throws exception
     *
     * @return void
     */
    public function testAuthWithInvalidChannelClassThrowsException(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Channel class TestApp\Broadcasting\InvalidChannel must implement ChannelInterface');

        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-app-id',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $mockUser = Double::for(EntityInterface::class);

        $broadcaster = $this->createPusherBroadcasterWithMock(
            $config,
            ['retrieveUserFromCakeRequest'],
            $pusher,
        );

        $broadcaster->expects('retrieveUserFromCakeRequest')
            ->times(minimum: 1)
            ->returns($mockUser);

        $broadcaster->registerChannel('invalid.{id}', InvalidChannel::class);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'invalid.123',
            'socket_id' => '123.456',
        ]);

        $broadcaster->auth($request);
    }

    /**
     * Test auth with non-existent channel class throws exception
     *
     * @return void
     */
    public function testAuthWithNonExistentChannelClassThrowsException(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Class NonExistentChannel not found');

        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $mockUser = Double::for(EntityInterface::class);

        $broadcaster = $this->createPusherBroadcasterWithMock(
            $config,
            ['retrieveUserFromCakeRequest'],
            $pusher,
        );

        $broadcaster->expects('retrieveUserFromCakeRequest')
            ->times(minimum: 1)
            ->returns($mockUser);

        $broadcaster->registerChannel('nonexistent.{id}', 'NonExistentChannel');

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'nonexistent.123',
            'socket_id' => '123.456',
        ]);

        $broadcaster->auth($request);
    }

    /**
     * Test auth with channel class that returns false throws InvalidChannelException
     *
     * @return void
     */
    public function testAuthWithChannelClassUnauthorizedThrowsException(): void
    {
        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionMessage('Unauthorized access to channel [private-orders.123].');

        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $mockUser = Double::for(EntityInterface::class);
        $mockUser->allows('get')->with('id')->returns(1);

        $broadcaster = $this->createPusherBroadcasterWithMock(
            $config,
            ['retrieveUserFromCakeRequest', 'getTableLocator'],
            $pusher,
        );

        $broadcaster->expects('retrieveUserFromCakeRequest')
            ->returns($mockUser);

        $broadcaster->expects('getTableLocator')
            ->returns($this->getTableLocator());

        $broadcaster->registerChannel('private-orders.{order}', UnauthorizedChannel::class);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'private-orders.123',
            'socket_id' => '123.456',
        ]);

        $broadcaster->auth($request);
    }

    /**
     * Test auth with channel class where user doesn't own resource
     *
     * @return void
     */
    public function testAuthWithChannelClassWrongUserThrowsException(): void
    {
        $this->expectException(InvalidChannelException::class);
        $this->expectExceptionMessage('Unauthorized access to channel [orders.124].');

        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();

        $mockUser = Double::for(EntityInterface::class);
        $mockUser->allows('get')->with('id')->returns(1);

        $broadcaster = $this->createPusherBroadcasterWithMock(
            $config,
            ['retrieveUserFromCakeRequest', 'getTableLocator'],
            $pusher,
        );

        $broadcaster->expects('retrieveUserFromCakeRequest')
            ->returns($mockUser);

        $broadcaster->expects('getTableLocator')
            ->returns($this->getTableLocator());

        $broadcaster->registerChannel('orders.{order}', TestOrderChannel::class);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'orders.124',
            'socket_id' => '123.456',
        ]);

        $broadcaster->auth($request);
    }

    /**
     * Test JSONP callback is ignored when jsonp is disabled (default)
     *
     * @return void
     */
    public function testValidAuthenticationResponseIgnoresCallbackWhenJsonpDisabled(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'jsonp' => false,
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('private-test', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $this->assertFalse($broadcaster->allowsJsonp());

        $request = new ServerRequest();
        $request = $request
            ->withQueryParams(['callback' => 'pusherCallback'])
            ->withParsedBody([
                'channel_name' => 'private-test',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->validAuthenticationResponse($request, []);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertEquals('test-key:test-signature', $result['auth']);
    }

    /**
     * Test JSONP is disabled by default when config omits jsonp
     *
     * @return void
     */
    public function testJsonpDisabledByDefaultWhenConfigOmitsFlag(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $this->assertFalse($broadcaster->allowsJsonp());

        $request = new ServerRequest();
        $request = $request
            ->withQueryParams(['callback' => 'pusherCallback'])
            ->withParsedBody([
                'channel_name' => 'private-test',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->validAuthenticationResponse($request, []);

        $this->assertIsArray($result);
    }

    /**
     * Test JSONP response is returned when jsonp is enabled and callback is present
     *
     * @return void
     */
    public function testValidAuthenticationResponseReturnsJsonpWhenEnabled(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'jsonp' => true,
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('private-test', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $this->assertTrue($broadcaster->allowsJsonp());

        $request = new ServerRequest();
        $request = $request
            ->withQueryParams(['callback' => 'pusherCallback'])
            ->withParsedBody([
                'channel_name' => 'private-test',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->validAuthenticationResponse($request, []);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringContainsString('application/javascript', $result->getType());
        $this->assertStringContainsString('pusherCallback(', (string)$result->getBody());
        $this->assertStringContainsString('test-key:test-signature', (string)$result->getBody());
        $this->assertStringEndsWith(');', (string)$result->getBody());
    }

    /**
     * Test JSONP enabled without callback still returns a plain array
     *
     * @return void
     */
    public function testValidAuthenticationResponseReturnsArrayWhenJsonpEnabledWithoutCallback(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'jsonp' => true,
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'private-test',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->validAuthenticationResponse($request, []);

        $this->assertIsArray($result);
        $this->assertEquals('test-key:test-signature', $result['auth']);
    }

    /**
     * Test JSONP callback can be read from the request body
     *
     * @return void
     */
    public function testValidAuthenticationResponseAcceptsJsonpCallbackFromBody(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'jsonp' => true,
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'private-test',
            'socket_id' => '123.456',
            'callback' => 'bodyCallback',
        ]);

        $result = $broadcaster->validAuthenticationResponse($request, []);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringContainsString('bodyCallback(', (string)$result->getBody());
    }

    /**
     * Test auth() returns a JSONP Response when jsonp is enabled
     *
     * @return void
     */
    public function testAuthReturnsJsonpResponseWhenEnabled(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'jsonp' => true,
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('private-test', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('private-test', fn($user): true => true);

        $request = new ServerRequest();
        $request = $request
            ->withQueryParams(['callback' => 'authCallback'])
            ->withParsedBody([
                'channel_name' => 'private-test',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringContainsString('authCallback(', (string)$result->getBody());
        $this->assertStringContainsString('test-key:test-signature', (string)$result->getBody());
    }

    /**
     * Test presence channel auth returns JSONP when enabled
     *
     * @return void
     */
    public function testPresenceValidAuthenticationResponseReturnsJsonpWhenEnabled(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'jsonp' => true,
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->with('presence-test', '123.456', '1', Argument::any())
            ->returns('{"auth":"test-key:presence-signature","channel_data":"{}"}');

        $mockEntity = Double::for(EntityInterface::class);
        $mockEntity->allows('get')->with('id')->returns(1);
        $mockEntity->allows('get')->with('full_name')->returns('Test User');
        $mockEntity->allows('get')->with('username')->returns('testuser');
        // ArrayAccess::offsetExists() carries only a tentative bool return,
        // which Double cannot infer a safe default for — stub the PHPUnit
        // `createStub` equivalent (false) explicitly.
        $mockEntity->allows('offsetExists')->returns(false);

        $broadcaster = $this->createPusherBroadcasterWithMock($config, ['resolveUserFromRequest'], $pusher);
        $broadcaster->allows('resolveUserFromRequest')->returns($mockEntity);

        $request = new ServerRequest();
        $request = $request
            ->withQueryParams(['callback' => 'presenceCallback'])
            ->withParsedBody([
                'channel_name' => 'presence-test',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->validAuthenticationResponse($request, ['id' => 1]);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringContainsString('presenceCallback(', (string)$result->getBody());
        $this->assertStringContainsString('test-key:presence-signature', (string)$result->getBody());
    }

    /**
     * Test bulkBroadcast uses triggerBatch in chunks of 10 when chunkSize is 10
     *
     * @return void
     */
    public function testBulkBroadcastUsesTriggerBatch(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $broadcasts = [];
        for ($i = 0; $i < 25; $i++) {
            $broadcasts[] = [
                'channel' => 'user.' . $i,
                'event' => 'Notify',
                'data' => ['i' => $i],
            ];
        }

        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(3)
            ->returns((object)['status' => 200]);
        $pusher->expects('trigger')->never();

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast($broadcasts, 10);
    }

    /**
     * Test bulkBroadcast respects configured max_batch_size
     *
     * @return void
     */
    public function testBulkBroadcastRespectsMaxBatchSize(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'bulk' => [
                'max_batch_size' => 5,
            ],
        ];

        $broadcasts = [];
        for ($i = 0; $i < 12; $i++) {
            $broadcasts[] = [
                'channel' => 'user.' . $i,
                'event' => 'Notify',
                'data' => ['i' => $i],
            ];
        }

        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(3)
            ->returns((object)['status' => 200]);

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast($broadcasts, 10);
    }

    /**
     * Test bulkBroadcast includes socket_id in batch entries
     *
     * @return void
     */
    public function testBulkBroadcastPassesSocketId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->with(Argument::satisfies(fn($batch): bool => is_array($batch) && count($batch) === 1
                && $batch[0]['channel'] === 'user.1'
                && $batch[0]['name'] === 'Notify'
                && $batch[0]['data'] === ['ok' => true]
                && ($batch[0]['socket_id'] ?? null) === '123.456'))
            ->returns((object)['status' => 200]);

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast([
            [
                'channel' => 'user.1',
                'event' => 'Notify',
                'data' => ['ok' => true],
                'socket' => '123.456',
            ],
        ]);
    }

    /**
     * Channel objects are unwrapped to wire names; encrypted singles split out.
     *
     * @return void
     */
    public function testBroadcastUnwrapsChannelObjectsAndSplitsEncrypted(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $triggerCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->times(2)
            ->resolves(function (mixed ...$args) use (&$triggerCalls): object {
                $triggerCalls[] = $args;

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->broadcast(
            [
                new PrivateChannel('a.1'),
                new EncryptedPrivateChannel('b.2'),
                new PresenceChannel('room'),
                new Channel('plain'),
            ],
            'My.Event-1',
            ['foo' => 'bar'],
        );

        $this->assertSame(
            [
                [['private-a.1', 'presence-room', 'plain'], 'My.Event-1', ['foo' => 'bar'], []],
                [['private-encrypted-b.2'], 'My.Event-1', ['foo' => 'bar'], []],
            ],
            $triggerCalls,
        );
    }

    /**
     * Plain fan-out is chunked at 100 channels per trigger call.
     *
     * @return void
     */
    public function testBroadcastChunksPlainChannelsAt100(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $chunkSizes = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->times(3)
            ->resolves(function (mixed ...$args) use (&$chunkSizes): object {
                $chunkSizes[] = count((array)$args[0]);

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $channels = [];
        for ($i = 0; $i < 250; $i++) {
            $channels[] = 'c' . $i;
        }
        $broadcaster->broadcast($channels, 'Ev', ['i' => 1]);

        $this->assertSame([100, 100, 50], $chunkSizes);
    }

    /**
     * A string `socket` payload key becomes `socket_id` param, never client data.
     *
     * @return void
     */
    public function testBroadcastPassesSocketExclusionAndStripsSocketKey(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $triggerCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->times(2)
            ->resolves(function (mixed ...$args) use (&$triggerCalls): object {
                $triggerCalls[] = $args;

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->broadcast(
            ['private-a', 'private-encrypted-b'],
            'Ev',
            ['foo' => 'bar', 'socket' => '111.222'],
        );

        $this->assertSame(
            [
                [['private-a'], 'Ev', ['foo' => 'bar'], ['socket_id' => '111.222']],
                [['private-encrypted-b'], 'Ev', ['foo' => 'bar'], ['socket_id' => '111.222']],
            ],
            $triggerCalls,
        );
    }

    /**
     * A null `socket` payload key is stripped, not leaked to clients.
     *
     * @return void
     */
    public function testBroadcastStripsNullSocketFromPayload(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $triggerCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$triggerCalls): object {
                $triggerCalls[] = $args;

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->broadcast(['chan'], 'Ev', ['socket' => null, 'x' => 1]);

        $this->assertSame([[['chan'], 'Ev', ['x' => 1], []]], $triggerCalls);
    }

    /**
     * An empty `socket` payload key sends no socket_id param.
     *
     * @return void
     */
    public function testBroadcastIgnoresEmptySocketId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $triggerCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$triggerCalls): object {
                $triggerCalls[] = $args;

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->broadcast(['chan'], 'Ev', ['socket' => '', 'x' => 1]);

        $this->assertSame([[['chan'], 'Ev', ['x' => 1], []]], $triggerCalls);
    }

    /**
     * Bulk batches default to 100 per triggerBatch call (this plugin's
     * self-hosted default). The hosted Pusher 10-event `batch_events`
     * limit is an external constraint to opt into via
     * `bulk.max_batch_size=10`, not the baked-in default.
     *
     * @return void
     */
    public function testBulkBroadcastCapsBatchAtHundredByDefault(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $batchSizes = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(3)
            ->resolves(function (mixed ...$args) use (&$batchSizes): object {
                $batchSizes[] = count((array)$args[0]);

                return (object)['status' => 200];
            });

        $broadcasts = [];
        for ($i = 0; $i < 250; $i++) {
            $broadcasts[] = [
                'channel' => 'user.' . $i,
                'event' => 'Notify',
                'data' => ['i' => $i],
            ];
        }

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast($broadcasts);

        $this->assertSame([100, 100, 50], $batchSizes);
    }

    /**
     * The `chunkSize` parameter default is 100, matching the default
     * `bulk.max_batch_size` ceiling, so the documented default is real.
     *
     * @return void
     */
    public function testBulkBroadcastDefaultsChunkSizeToHundred(): void
    {
        $parameter = (new ReflectionMethod(PusherBroadcaster::class, 'bulkBroadcast'))
            ->getParameters()[1];

        $this->assertSame('chunkSize', $parameter->getName());
        $this->assertTrue($parameter->isDefaultValueAvailable());
        $this->assertSame(100, $parameter->getDefaultValue());
    }

    /**
     * With a raised config ceiling but no explicit chunk size, batches
     * still use the default chunk size of 100 (not the raised ceiling).
     *
     * @return void
     */
    public function testBulkBroadcastDefaultChunkSizeIsHundredEvenWithRaisedConfigCeiling(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'bulk' => [
                'max_batch_size' => 200,
            ],
        ];

        $batchSizes = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(3)
            ->resolves(function (mixed ...$args) use (&$batchSizes): object {
                $batchSizes[] = count((array)$args[0]);

                return (object)['status' => 200];
            });

        $broadcasts = [];
        for ($i = 0; $i < 250; $i++) {
            $broadcasts[] = [
                'channel' => 'user.' . $i,
                'event' => 'Notify',
                'data' => ['i' => $i],
            ];
        }

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast($broadcasts);

        $this->assertSame([100, 100, 50], $batchSizes);
    }

    /**
     * Self-hosted large batches need both the config ceiling and the
     * chunk size raised: config 200 plus chunk 200 sends 150 items in
     * one batch call.
     *
     * @return void
     */
    public function testBulkBroadcastHonoursExplicitChunkSizeWhenConfigCeilingRaised(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'bulk' => [
                'max_batch_size' => 200,
            ],
        ];

        $batchSizes = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$batchSizes): object {
                $batchSizes[] = count((array)$args[0]);

                return (object)['status' => 200];
            });

        $broadcasts = [];
        for ($i = 0; $i < 150; $i++) {
            $broadcasts[] = [
                'channel' => 'user.' . $i,
                'event' => 'Notify',
                'data' => ['i' => $i],
            ];
        }

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast($broadcasts, 200);

        $this->assertSame([150], $batchSizes);
    }

    /**
     * An empty-string bulk socket is omitted from the batch entry, like
     * the single broadcast path treats it; the Pusher SDK rejects an
     * empty `socket_id`.
     *
     * @return void
     */
    public function testBulkBroadcastOmitsEmptyStringSocketId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $batchCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$batchCalls): object {
                $batchCalls[] = $args[0];

                return (object)['status' => 200];
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast([
            [
                'channel' => 'user.1',
                'event' => 'Notify',
                'data' => ['ok' => true],
                'socket' => '',
            ],
        ]);

        $this->assertSame(
            [
                [
                    ['channel' => 'user.1', 'name' => 'Notify', 'data' => ['ok' => true]],
                ],
            ],
            $batchCalls,
        );
        $this->assertArrayNotHasKey('socket_id', $batchCalls[0][0]);
    }

    /**
     * An invalid (non-string) bulk socket throws during normalization,
     * before any batch is sent.
     *
     * @return void
     */
    public function testBulkBroadcastRejectsInvalidSocketBeforeSending(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')->never();

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('socket');

        $broadcaster->bulkBroadcast([
            [
                'channel' => 'user.1',
                'event' => 'Notify',
                'data' => ['ok' => true],
                'socket' => '123.456',
            ],
            [
                'channel' => 'user.2',
                'event' => 'Notify',
                'data' => ['ok' => true],
                'socket' => 123,
            ],
        ]);
    }

    /**
     * An integer `socket` payload value is invalid input, not a silently
     * dropped exclusion: it throws before anything is sent.
     *
     * @return void
     */
    public function testBroadcastRejectsIntegerSocket(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')->never();

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('socket');

        $broadcaster->broadcast(['chan'], 'Ev', ['x' => 1, 'socket' => 123]);
    }

    /**
     * An array `socket` payload value throws before anything is sent.
     *
     * @return void
     */
    public function testBroadcastRejectsArraySocket(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('trigger')->never();

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('socket');

        $broadcaster->broadcast(['chan'], 'Ev', ['x' => 1, 'socket' => ['1.1']]);
    }

    /**
     * Encrypted bulk entries keep their wire channel and socket_id in the batch.
     *
     * The Pusher SDK encrypts each batch entry independently, so encrypted
     * entries may share a batch call with plain entries.
     *
     * @return void
     */
    public function testBulkBroadcastKeepsEncryptedEntriesInBatch(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $batchCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('triggerBatch')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$batchCalls): object {
                $batchCalls[] = $args[0];

                return (object)['status' => 200];
            });
        $pusher->expects('trigger')->never();

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->bulkBroadcast([
            [
                'channel' => 'private-encrypted-orders.1',
                'event' => 'Ev',
                'data' => ['a' => 1],
                'socket' => '9.9',
            ],
            [
                'channel' => new PrivateChannel('orders.2'),
                'event' => 'Ev2',
                'data' => ['b' => 2],
            ],
            [
                'channel' => new EncryptedPrivateChannel('orders.3'),
                'event' => 'Ev3',
                'data' => ['c' => 3],
            ],
        ]);

        $this->assertSame(
            [
                [
                    ['channel' => 'private-encrypted-orders.1', 'name' => 'Ev', 'data' => ['a' => 1], 'socket_id' => '9.9'],
                    ['channel' => 'private-orders.2', 'name' => 'Ev2', 'data' => ['b' => 2]],
                    ['channel' => 'private-encrypted-orders.3', 'name' => 'Ev3', 'data' => ['c' => 3]],
                ],
            ],
            $batchCalls,
        );
    }

    /**
     * A non-string socket_id is a clean 400, not a TypeError fatal.
     *
     * @return void
     */
    public function testAuthRejectsNonStringSocketId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherStub();
        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('private-test', fn($user): true => true);

        $request = new ServerRequest();
        $request = $request->withParsedBody([
            'channel_name' => 'private-test',
            'socket_id' => ['1.2'],
        ]);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('Missing required parameters: socket_id');

        $broadcaster->auth($request);
    }

    /**
     * Presence member data returned by the channel callback reaches the client.
     *
     * @return void
     */
    public function testAuthPresenceUsesChannelCallbackArrayAsUserInfo(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('presence-room', fn($user): array => [
            'id' => 5,
            'name' => 'Ada',
            'email' => 'a@x.io',
        ]);

        $entity = new Entity(['id' => 5, 'full_name' => 'Ada L', 'username' => 'ada']);
        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity($entity))
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame(
            [['presence-room', '123.456', '5', ['id' => 5, 'name' => 'Ada', 'email' => 'a@x.io']]],
            $presenceCalls,
        );
    }

    /**
     * An array-returning user resolver (the BaseBroadcaster contract) works
     * for presence auth when the channel callback returns true.
     *
     * @return void
     */
    public function testAuthPresenceWithArrayUserResolver(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerUserResolver(fn(): array => ['id' => 7, 'full_name' => 'Ada']);
        $broadcaster->registerChannel('presence-room', fn($user): true => true);

        $request = (new ServerRequest())->withParsedBody([
            'channel_name' => 'presence-room',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame(
            [['presence-room', '123.456', '7', ['id' => 7, 'name' => 'Ada']]],
            $presenceCalls,
        );
    }

    /**
     * A presence callback `id` must not grant access without an
     * authenticated user: the callback array is member data only, never
     * the top-level Pusher `user_id`.
     *
     * @return void
     */
    public function testAuthPresenceCallbackIdWithoutAuthenticatedUserIsDenied(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->allows('authorizePresenceChannel')
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('presence-room', fn($user): array => [
            'id' => 999,
            'name' => 'Fake',
        ]);

        $request = (new ServerRequest())->withParsedBody([
            'channel_name' => 'presence-room',
            'socket_id' => '123.456',
        ]);

        try {
            $broadcaster->auth($request);
            $this->fail(
                'Expected BroadcastingException (403) for unauthenticated presence auth, '
                . 'but it was granted: ' . json_encode($presenceCalls),
            );
        } catch (BroadcastingException $exception) {
            $this->assertSame(403, $exception->getCode());
            $this->assertStringContainsString(
                'User not authenticated for presence channel',
                $exception->getMessage(),
            );
            $this->assertSame([], $presenceCalls);
        }
    }

    /**
     * A presence callback `id` must not override the authenticated user:
     * top-level `user_id` comes from the resolved user, while the callback
     * array (including its own `id`) is only `user_info` member data.
     *
     * @return void
     */
    public function testAuthPresenceCallbackIdDoesNotOverrideAuthenticatedUserId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('presence-room', fn($user): array => [
            'id' => 999,
            'name' => 'Fake',
        ]);

        $entity = new Entity(['id' => 7, 'full_name' => 'Real Name', 'username' => 'real']);
        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity($entity))
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame(
            [['presence-room', '123.456', '7', ['id' => 999, 'name' => 'Fake']]],
            $presenceCalls,
        );
    }

    /**
     * A presence callback without `id` uses the authenticated user id as
     * top-level `user_id` and the callback array as `user_info`.
     *
     * @return void
     */
    public function testAuthPresenceCallbackWithoutIdUsesAuthenticatedUserId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('presence-room', fn($user): array => [
            'name' => 'Fake',
        ]);

        $entity = new Entity(['id' => 7, 'full_name' => 'Real Name', 'username' => 'real']);
        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity($entity))
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame(
            [['presence-room', '123.456', '7', ['name' => 'Fake']]],
            $presenceCalls,
        );
    }

    /**
     * A boolean presence callback falls back to the formatted
     * authenticated user for both `user_id` and `user_info`.
     *
     * @return void
     */
    public function testAuthPresenceBoolCallbackUsesFormattedAuthenticatedUser(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerChannel('presence-room', fn($user): true => true);

        $entity = new Entity(['id' => 7, 'full_name' => 'Real Name', 'username' => 'real']);
        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity($entity))
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame(
            [['presence-room', '123.456', '7', ['id' => 7, 'name' => 'Real Name']]],
            $presenceCalls,
        );
    }

    /**
     * An array-returning user resolver works for user authentication.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserWithArrayUserResolver(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $userCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authenticateUser')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$userCalls): string {
                $userCalls[] = $args;

                return '{"auth":"test-key:test-signature","user_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerUserResolver(fn(): array => ['id' => 7, 'full_name' => 'Ada']);

        $request = (new ServerRequest())->withParsedBody(['socket_id' => '123.456']);
        $result = $broadcaster->resolveAuthenticatedUser($request);

        $this->assertSame(['auth' => 'test-key:test-signature', 'user_data' => '{}'], $result);
        $this->assertSame(
            [['123.456', ['id' => 7, 'user_info' => ['id' => 7, 'name' => 'Ada']]]],
            $userCalls,
        );
    }

    /**
     * A Cake identity wrapping an array (stateless auth) resolves without fatal.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserWithArrayIdentity(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $userCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authenticateUser')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$userCalls): string {
                $userCalls[] = $args;

                return '{"auth":"test-key:test-signature","user_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity(['id' => 7, 'full_name' => 'Ada']))
            ->withParsedBody(['socket_id' => '123.456']);
        $result = $broadcaster->resolveAuthenticatedUser($request);

        $this->assertSame(['auth' => 'test-key:test-signature', 'user_data' => '{}'], $result);
        $this->assertSame(
            [['123.456', ['id' => 7, 'user_info' => ['id' => 7, 'name' => 'Ada']]]],
            $userCalls,
        );
    }

    /**
     * A private channel callback receives the user-resolver user when the
     * request carries no identity attribute.
     *
     * @return void
     */
    public function testAuthPrivateUsesArrayUserResolverWhenNoIdentity(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $pusher = $this->createPusherMock();
        $pusher->expects('authorizeChannel')
            ->with('private-room', '123.456')
            ->returns('{"auth":"test-key:test-signature"}');

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerUserResolver(fn(): array => ['id' => 7]);

        $seenUser = null;
        $broadcaster->registerChannel('private-room', function (array $user) use (&$seenUser): bool {
            $seenUser = $user;

            return ($user['id'] ?? null) === 7;
        });

        $request = (new ServerRequest())->withParsedBody([
            'channel_name' => 'private-room',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame(['id' => 7], $seenUser);
    }

    /**
     * A presence channel callback and the top-level `user_id` both come
     * from an entity returned by the user resolver when the request
     * carries no identity attribute.
     *
     * @return void
     */
    public function testAuthPresenceUsesEntityUserResolverWhenNoIdentity(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerUserResolver(fn(): Entity => new Entity(['id' => 7, 'full_name' => 'Ada']));

        $seenUser = null;
        $broadcaster->registerChannel('presence-room', function ($user) use (&$seenUser): bool {
            $seenUser = $user;

            return $user instanceof EntityInterface ? $user->get('id') === 7 : ($user['id'] ?? null) === 7;
        });

        $request = (new ServerRequest())->withParsedBody([
            'channel_name' => 'presence-room',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertInstanceOf(EntityInterface::class, $seenUser);
        $this->assertSame(7, $seenUser->get('id'));
        $this->assertSame(
            [['presence-room', '123.456', '7', ['id' => 7, 'name' => 'Ada']]],
            $presenceCalls,
        );
    }

    /**
     * A user resolver returning null falls back to the request identity
     * for both the channel callback and the presence `user_id`.
     *
     * @return void
     */
    public function testAuthPresenceFallsBackToIdentityWhenUserResolverReturnsNull(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerUserResolver(fn(): mixed => null);

        $seenUser = null;
        $broadcaster->registerChannel('presence-room', function ($user) use (&$seenUser): bool {
            $seenUser = $user;

            return $user instanceof EntityInterface ? $user->get('id') === 7 : ($user['id'] ?? null) === 7;
        });

        $entity = new Entity(['id' => 7, 'full_name' => 'Real Name', 'username' => 'real']);
        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity($entity))
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame($entity, $seenUser);
        $this->assertSame(
            [['presence-room', '123.456', '7', ['id' => 7, 'name' => 'Real Name']]],
            $presenceCalls,
        );
    }

    /**
     * The user resolver wins over the request identity for both the
     * channel callback and the presence `user_id` (single source).
     *
     * @return void
     */
    public function testAuthPresenceResolverUserWinsOverIdentityForCallbackAndUserId(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
        $broadcaster->registerUserResolver(
            fn(): Entity => new Entity(['id' => 8, 'full_name' => 'Resolver Eight']),
        );

        $seenUser = null;
        $broadcaster->registerChannel('presence-room', function ($user) use (&$seenUser): bool {
            $seenUser = $user;

            return $user instanceof EntityInterface ? $user->get('id') === 8 : ($user['id'] ?? null) === 8;
        });

        $entity = new Entity(['id' => 7, 'full_name' => 'Identity Seven', 'username' => 'seven']);
        $request = (new ServerRequest())
            ->withAttribute('identity', new Identity($entity))
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertInstanceOf(EntityInterface::class, $seenUser);
        $this->assertSame(8, $seenUser->get('id'));
        $this->assertSame(
            [['presence-room', '123.456', '8', ['id' => 8, 'name' => 'Resolver Eight']]],
            $presenceCalls,
        );
    }

    /**
     * An empty or id-less user resolver result authenticates no user:
     * `resolveAuthenticatedUser()` returns null and never calls
     * `authenticateUser()` with a missing id.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserWithEmptyOrIdLessUserResolverReturnsNull(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        foreach ([[], ['name' => 'x']] as $resolverResult) {
            $pusher = $this->createPusherMock();
            $pusher->expects('authenticateUser')->never();

            $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
            $broadcaster->registerUserResolver(fn(): array => $resolverResult);

            $request = (new ServerRequest())->withParsedBody(['socket_id' => '123.456']);

            $this->assertNull($broadcaster->resolveAuthenticatedUser($request));
        }
    }

    /**
     * An empty or id-less user resolver result denies presence auth
     * cleanly and never calls `authorizePresenceChannel()`.
     *
     * @return void
     */
    public function testAuthPresenceWithEmptyOrIdLessUserResolverIsDenied(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        foreach ([[], ['name' => 'x']] as $resolverResult) {
            $presenceCalls = [];
            $pusher = $this->createPusherMock();
            $pusher->allows('authorizePresenceChannel')
                ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                    $presenceCalls[] = $args;

                    return '{"auth":"test-key:test-signature","channel_data":"{}"}';
                });

            $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);
            $broadcaster->registerUserResolver(fn(): array => $resolverResult);
            $broadcaster->registerChannel('presence-room', fn($user): true => true);

            $request = (new ServerRequest())->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

            try {
                $broadcaster->auth($request);
                $this->fail('Expected presence auth to be denied for an unusable user resolver result.');
            } catch (BroadcastingException $exception) {
                $this->assertSame(403, $exception->getCode());
                $this->assertStringContainsString(
                    'User not authenticated for presence channel',
                    $exception->getMessage(),
                );
                $this->assertSame([], $presenceCalls);
            }
        }
    }

    /**
     * A bare entity stored directly as the `identity` attribute (not
     * wrapped in an Identity) resolves without a fatal.
     *
     * @return void
     */
    public function testAuthPresenceWithBareEntityIdentityAttribute(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ];

        $presenceCalls = [];
        $pusher = $this->createPusherMock();
        $pusher->expects('authorizePresenceChannel')
            ->times(1)
            ->resolves(function (mixed ...$args) use (&$presenceCalls): string {
                $presenceCalls[] = $args;

                return '{"auth":"test-key:test-signature","channel_data":"{}"}';
            });

        $broadcaster = $this->createPusherBroadcasterWithStub($config, $pusher);

        $seenUser = null;
        $broadcaster->registerChannel('presence-room', function ($user) use (&$seenUser): bool {
            $seenUser = $user;

            return $user instanceof EntityInterface ? $user->get('id') === 9 : ($user['id'] ?? null) === 9;
        });

        $entity = new Entity(['id' => 9, 'full_name' => 'Bare Entity', 'username' => 'bare']);
        $request = (new ServerRequest())
            ->withAttribute('identity', $entity)
            ->withParsedBody([
                'channel_name' => 'presence-room',
                'socket_id' => '123.456',
            ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertSame($entity, $seenUser);
        $this->assertSame(
            [['presence-room', '123.456', '9', ['id' => 9, 'name' => 'Bare Entity']]],
            $presenceCalls,
        );
    }

    /**
     * Encrypted private auth via the real Pusher client includes shared_secret.
     *
     * @return void
     */
    public function testAuthEncryptedChannelIncludesSharedSecretWithRealClient(): void
    {
        $config = [
            'app_id' => 'test-app-id',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'options' => [
                'encryption_master_key_base64' => base64_encode(random_bytes(32)),
            ],
        ];

        $broadcaster = new TestablePusherBroadcaster($config);
        $broadcaster->registerChannel('private-encrypted-orders.{orderId}', fn($user, $orderId): true => true);

        $request = (new ServerRequest())->withParsedBody([
            'channel_name' => 'private-encrypted-orders.1',
            'socket_id' => '123.456',
        ]);

        $result = $broadcaster->auth($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('auth', $result);
        $this->assertArrayHasKey('shared_secret', $result);
        $this->assertNotSame('', $result['shared_secret']);
    }
}
