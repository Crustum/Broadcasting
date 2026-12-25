<?php
declare(strict_types=1);

namespace Crustum\Broadcasting\Test\TestCase\Broadcaster;

use ArrayAccess;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\TestSuite\TestCase;
use Crustum\Broadcasting\Broadcaster\MercureBroadcaster;
use Crustum\Broadcasting\Channel\Channel;
use Crustum\Broadcasting\Channel\EncryptedPrivateChannel;
use Crustum\Broadcasting\Channel\PresenceChannel;
use Crustum\Broadcasting\Channel\PrivateChannel;
use Crustum\Broadcasting\Exception\BroadcastingException;
use Crustum\Broadcasting\Exception\InvalidChannelException;
use Crustum\Broadcasting\Mercure\ChannelEncrypter;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\Dir;
use Jose\Component\Encryption\JWEBuilder;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\Serializer\CompactSerializer;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Update;
use TestApp\Broadcasting\TestOrderChannel;

/**
 * MercureBroadcaster Test Case
 *
 * Covers auth validation, the JSON auth response with its authorization
 * cookie, per-channel grants, publish batching, the update envelope shape,
 * encryption guards, and topic names.
 */
class MercureBroadcasterTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'plugin.Crustum\Broadcasting.Orders',
    ];

    /**
     * @var list<\Symfony\Component\Mercure\Update>
     */
    protected array $published = [];

    /**
     * @var \Symfony\Component\Mercure\HubInterface
     */
    protected mixed $hub;

    /**
     * @var \Symfony\Component\Mercure\Jwt\TokenFactoryInterface
     */
    protected mixed $tokenFactory;

    /**
     * @var list<array{grants: list<\Symfony\Component\Mercure\Jwt\Grant>, claims: array<string, mixed>}>
     */
    protected array $tokenRequests = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->published = [];
        $this->tokenRequests = [];
        $this->tokenFactory = Double::for(TokenFactoryInterface::class);
        $this->tokenFactory->allows('create')->resolves(function (...$args): string {
            $this->tokenRequests[] = [
                'grants' => $args[0] ?? [],
                'claims' => $args[1] ?? [],
            ];

            return 'test-jwt';
        });

        $this->hub = Double::for(HubInterface::class);
        $this->hub->allows('getFactory')->returns($this->tokenFactory);
        $this->hub->allows('getPublicUrl')->returns('https://hub.test/.well-known/mercure');
        $this->hub->allows('getCookieName')->returns('mercureAuthorization');
        $this->hub->allows('publish')->resolves(function (mixed ...$args): string {
            $update = $args[0] ?? null;
            assert($update instanceof Update);
            $this->published[] = $update;

            return 'urn:uuid:test';
        });
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->hub = Double::for(HubInterface::class);
        $this->tokenFactory = Double::for(TokenFactoryInterface::class);
        $this->published = [];
        $this->tokenRequests = [];

        parent::tearDown();
    }

    /**
     * Build a broadcaster with the hub mock injected.
     *
     * @param array<string, mixed> $configOverrides Config overrides
     * @return \Crustum\Broadcasting\Broadcaster\MercureBroadcaster
     */
    protected function broadcaster(array $configOverrides = []): MercureBroadcaster
    {
        $broadcaster = new MercureBroadcaster($this->mercureConfig($configOverrides));

        $property = (new ReflectionClass($broadcaster))->getProperty('hub');
        $property->setValue($broadcaster, $this->hub);

        return $broadcaster;
    }

    /**
     * @param array<string, mixed> $overrides Overrides
     * @return array<string, mixed>
     */
    protected function mercureConfig(array $overrides = []): array
    {
        return $overrides + [
            'url' => 'https://hub.test/.well-known/mercure',
            'secret' => str_repeat('s', 32),
        ];
    }

    /**
     * Build a request carrying channel names.
     *
     * The request host matches the hub host so the authorization cookie
     * domain resolves without a second-level-domain mismatch.
     *
     * @param array<mixed> $channelNames Channel names
     * @param array<string, mixed>|object|null $user Authenticated user payload or entity
     * @param string $host Application host
     * @return \Cake\Http\ServerRequest
     */
    protected function authRequest(array $channelNames, array|object|null $user = null, string $host = 'hub.test'): ServerRequest
    {
        $request = (new ServerRequest([
            'url' => '/broadcasting/auth',
            'environment' => [
                'HTTP_HOST' => $host,
                'REQUEST_URI' => '/broadcasting/auth',
            ],
        ]))->withParsedBody(['channel_names' => $channelNames]);

        if ($user !== null) {
            $identity = new class ($user) {
                /**
                 * @param array<string, mixed>|object $user User payload or entity
                 */
                public function __construct(private array|object $user)
                {
                }

                /**
                 * @return array<string, mixed>|object
                 */
                public function getOriginalData(): array|object
                {
                    return $this->user;
                }
            };

            $request = $request->withAttribute('identity', $identity);
        }

        return $request;
    }

    /**
     * Decode the JSON body of an auth response.
     *
     * @param \Cake\Http\Response $response Auth response
     * @return array<string, mixed>
     */
    protected function authBody(Response $response): array
    {
        /** @var array<string, mixed> */
        return json_decode((string)$response->getBody(), true);
    }

    /**
     * Decode an update envelope.
     *
     * @param \Symfony\Component\Mercure\Update $update Update
     * @return array<string, mixed>
     */
    protected function envelope(Update $update): array
    {
        /** @var array<string, mixed> */
        return json_decode($update->getData(), true);
    }

    /**
     * @return void
     */
    public function testGetName(): void
    {
        $this->assertSame('mercure', $this->broadcaster()->getName());
    }

    /**
     * @return void
     */
    public function testIsNotAsyncByDefault(): void
    {
        $this->assertFalse($this->broadcaster()->isAsync());
    }

    /**
     * @return void
     */
    public function testIsAsyncWhenConfigured(): void
    {
        $this->assertTrue($this->broadcaster(['async' => true])->isAsync());
    }

    /**
     * Broadcasting through the built-in hub outside FrankenPHP fails at
     * publish time, pointing at the missing `url` option.
     *
     * @return void
     */
    public function testBroadcastWithoutFrankenPhpHubFailsAtPublishTime(): void
    {
        if (function_exists('mercure_publish')) {
            $this->markTestSkipped('FrankenPHP hub available.');
        }

        $broadcaster = new MercureBroadcaster(['secret' => str_repeat('s', 32)]);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('"url"');

        $broadcaster->broadcast(['chat'], 'message');
    }

    /**
     * @return void
     */
    public function testAuthDeniesEmptyChannelNames(): void
    {
        $this->expectException(InvalidChannelException::class);

        $this->broadcaster()->auth($this->authRequest([]));
    }

    /**
     * @return void
     */
    public function testAuthDeniesNonStringChannelNames(): void
    {
        $this->expectException(InvalidChannelException::class);

        $this->broadcaster()->auth($this->authRequest(['private-a', 42]));
    }

    /**
     * @return void
     */
    public function testAuthDeniesOversizedBatches(): void
    {
        $this->expectException(InvalidChannelException::class);

        $this->broadcaster()->auth($this->authRequest(array_fill(0, 101, 'private-a')));
    }

    /**
     * Auth answers public channels with a cookie and unflagged entries.
     *
     * @return void
     */
    public function testAuthSetsCookieWithNoGrantsWhenEveryChannelIsPublic(): void
    {
        $broadcaster = $this->broadcaster();

        $response = $broadcaster->auth($this->authRequest(['public-a']));
        $body = $this->authBody($response);

        $this->assertSame([['name' => 'public-a']], $body['channel_names']);
        $this->assertSame(300, $body['expires_in']);
        $this->assertSame('https://crustum.cake/echo/', $body['topic_prefix']);
        $this->assertTrue($body['client_events']);
        $this->assertSame([], $this->tokenRequests[0]['grants']);

        $cookie = $response->getCookie('mercureAuthorization');
        $this->assertNotNull($cookie);
        $this->assertSame('test-jwt', $cookie['value']);
    }

    /**
     * Auth deduplicates repeated channel names into one entry.
     *
     * @return void
     */
    public function testAuthDeduplicatesRequestedChannels(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1]);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $body = $this->authBody(
            $broadcaster->auth($this->authRequest(['private-a', 'private-a'], ['id' => 1])),
        );

        $this->assertCount(1, $body['channel_names']);
    }

    /**
     * Auth flags a denied channel and keeps the granted ones.
     *
     * @return void
     */
    public function testAuthFlagsDeniedChannelAndKeepsGrantedOnes(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1]);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $body = $this->authBody(
            $broadcaster->auth($this->authRequest(['private-a', 'private-b'], ['id' => 1])),
        );

        $this->assertSame('private-a', $body['channel_names'][0]['name']);
        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);
        $this->assertSame('private-b', $body['channel_names'][1]['name']);
        $this->assertTrue($body['channel_names'][1]['denied']);
    }

    /**
     * Auth rejects a hub on a different second-level domain.
     *
     * @return void
     */
    public function testAuthRejectsHubOnDifferentSecondLevelDomain(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('private-a', fn(): true => true);

        try {
            $broadcaster->auth($this->authRequest(['private-a'], ['id' => 1], 'other.test'));
            $this->fail('Expected BroadcastingException for the domain mismatch.');
        } catch (BroadcastingException $broadcastingException) {
            $this->assertStringContainsString('public_url', $broadcastingException->getMessage());
        }
    }

    /**
     * Auth grants a presence channel its member payload.
     *
     * @return void
     */
    public function testAuthGrantsPresenceChannelWithPayload(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['id' => 7]);
        $broadcaster->registerChannel('presence-room', fn(): array => ['id' => 7, 'name' => 'Ada']);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['presence-room'], ['id' => 7])));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);

        $grants = $this->tokenRequests[0]['grants'];
        $presenceGrant = null;
        foreach ($grants as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame(['subscribe'], $presenceGrant->actions);
        $this->assertSame('7', $presenceGrant->payload['user_id']);
        $this->assertSame(['id' => 7, 'name' => 'Ada'], $presenceGrant->payload['user_info']);
    }

    /**
     * Auth prefers the entity broadcast identifier over the raw id.
     *
     * @return void
     */
    public function testAuthPrefersEntityBroadcastIdentifier(): void
    {
        $entity = new class extends Entity {
            /**
             * Custom broadcasting identifier.
             *
             * @return string
             */
            public function getBroadcastIdentifier(): string
            {
                return 'user-' . $this->get('id');
            }
        };
        $entity->set('id', 9);

        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('presence-room', fn(): array => ['id' => 9, 'name' => 'Ada']);

        $broadcaster->auth($this->authRequest(['presence-room'], $entity));

        $grants = $this->tokenRequests[0]['grants'];
        $presenceGrant = null;
        foreach ($grants as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame('user-9', $presenceGrant->payload['user_id']);
    }

    /**
     * Auth falls back to the entity id without a custom identifier.
     *
     * @return void
     */
    public function testAuthFallsBackToEntityId(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('presence-room', fn(): array => ['id' => 4, 'name' => 'Bo']);

        $broadcaster->auth($this->authRequest(['presence-room'], new Entity(['id' => 4])));

        $grants = $this->tokenRequests[0]['grants'];
        $presenceGrant = null;
        foreach ($grants as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame('4', $presenceGrant->payload['user_id']);
    }

    /**
     * A channel class registered on a pattern without a model parameter
     * fails with a typed broadcasting exception instead of a generic one.
     *
     * @return void
     */
    public function testAuthChannelClassWithoutModelParameterThrowsBroadcastingException(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('private-room', TestOrderChannel::class);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('requires a model parameter');

        $broadcaster->auth($this->authRequest(['private-room'], ['id' => 1]));
    }

    /**
     * User authentication normalizes an entity returned by the user
     * resolver into an array payload instead of raising a TypeError.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserNormalizesEntityResolver(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(
            fn(): Entity => new Entity(['id' => 7, 'full_name' => 'Ada', 'email' => 'ada@example.com']),
        );

        $this->assertSame(
            ['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.com'],
            $broadcaster->resolveAuthenticatedUser($this->authRequest([])),
        );
    }

    /**
     * User authentication keeps an array resolver payload as-is.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserKeepsArrayResolverPayload(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1, 'name' => 'Test User']);

        $this->assertSame(
            ['id' => 1, 'name' => 'Test User'],
            $broadcaster->resolveAuthenticatedUser($this->authRequest([])),
        );
    }

    /**
     * User authentication falls back to the request identity when no
     * resolver is registered, mirroring channel authorization.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserFallsBackToRequestIdentity(): void
    {
        $broadcaster = $this->broadcaster();

        $this->assertSame(
            ['id' => 5, 'name' => 'Grace'],
            $broadcaster->resolveAuthenticatedUser(
                $this->authRequest([], new Entity(['id' => 5, 'full_name' => 'Grace'])),
            ),
        );
    }

    /**
     * User authentication returns null when the resolver yields no
     * usable user instead of minting an empty identity.
     *
     * @return void
     */
    public function testResolveAuthenticatedUserReturnsNullForUnusableResolver(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): Entity => new Entity(['full_name' => 'Ada']));

        $this->assertNull($broadcaster->resolveAuthenticatedUser($this->authRequest([])));
    }

    /**
     * Presence user_info id matches the broadcast identifier used as
     * user_id, even when it differs from the entity id field.
     *
     * @return void
     */
    public function testPresenceUserInfoIdMatchesBroadcastIdentifier(): void
    {
        $entity = new class extends Entity {
            /**
             * Custom broadcasting identifier.
             *
             * @return string
             */
            public function getBroadcastIdentifier(): string
            {
                return 'user-' . $this->get('id');
            }
        };
        $entity->set('id', 9);
        $entity->set('full_name', 'Ada');

        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('presence-room', fn(): true => true);

        $broadcaster->auth($this->authRequest(['presence-room'], $entity));

        $grants = $this->tokenRequests[0]['grants'];
        $presenceGrant = null;
        foreach ($grants as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame('user-9', $presenceGrant->payload['user_id']);
        $this->assertSame('user-9', $presenceGrant->payload['user_info']['id']);
    }

    /**
     * Auth exposes the JWK for an authorized encrypted channel.
     *
     * @return void
     */
    public function testAuthReturnsJwkForEncryptedChannel(): void
    {
        if (!class_exists(JWEBuilder::class)) {
            $this->markTestSkipped('web-token/jwt-library is not installed.');
        }

        $broadcaster = $this->broadcaster([
            'encryption_key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1]);
        $broadcaster->registerChannel('private-encrypted-a', fn(): true => true);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-encrypted-a'], ['id' => 1])));

        $this->assertArrayHasKey('jwk', $body['channel_names'][0]);
        $this->assertSame('oct', $body['channel_names'][0]['jwk']['kty']);
    }

    /**
     * @return void
     */
    public function testBroadcastPublishesSingleUnprivateUpdateForPublicChannels(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->broadcast(['public-a', 'public-b'], 'Tick', ['n' => 1]);

        $this->assertCount(1, $this->published);
        $update = $this->published[0];
        $this->assertFalse($update->isPrivate());
        $this->assertSame(
            [$broadcaster->topic('public-a'), $broadcaster->topic('public-b')],
            $update->getTopics(),
        );
        $this->assertSame(
            ['channels' => ['public-a', 'public-b'], 'event' => 'Tick', 'payload' => ['n' => 1]],
            $this->envelope($update),
        );
    }

    /**
     * @return void
     */
    public function testBroadcastPublishesOnePrivateUpdatePerGuardedChannel(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->broadcast(['private-a', 'private-b'], 'Tick', ['n' => 1]);

        $this->assertCount(2, $this->published);
        foreach ($this->published as $update) {
            $this->assertTrue($update->isPrivate());
            $this->assertCount(1, $update->getTopics());
        }

        $this->assertSame([$broadcaster->topic('private-a')], $this->published[0]->getTopics());
        $this->assertSame([$broadcaster->topic('private-b')], $this->published[1]->getTopics());
    }

    /**
     * @return void
     */
    public function testBroadcastStripsSocketIntoEnvelope(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->broadcast(['public-a'], 'Tick', ['n' => 1, 'socket' => 'socket-1']);

        $this->assertCount(1, $this->published);
        $this->assertSame(
            [
                'channels' => ['public-a'],
                'event' => 'Tick',
                'payload' => ['n' => 1],
                'socket' => 'socket-1',
            ],
            $this->envelope($this->published[0]),
        );
    }

    /**
     * @return void
     */
    public function testBroadcastSplitsMixedBatch(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->broadcast(['public-a', 'private-a'], 'Tick', ['n' => 1]);

        $this->assertCount(2, $this->published);
        $this->assertFalse($this->published[0]->isPrivate());
        $this->assertTrue($this->published[1]->isPrivate());
    }

    /**
     * @return void
     */
    public function testBroadcastWrapsHubExceptions(): void
    {
        $this->hub = Double::for(HubInterface::class);
        $this->hub->allows('getFactory')->returns($this->tokenFactory);
        $this->hub->allows('publish')->throws(new RuntimeException('hub down'));

        $broadcaster = $this->broadcaster();

        try {
            $broadcaster->broadcast(['public-a'], 'Tick');
            $this->fail('Expected BroadcastingException.');
        } catch (BroadcastingException $broadcastingException) {
            $this->assertStringContainsString('Mercure error: hub down.', $broadcastingException->getMessage());
            $this->assertInstanceOf(RuntimeException::class, $broadcastingException->getPrevious());
        }
    }

    /**
     * @return void
     */
    public function testBroadcastRejectsEncryptedChannelsWithoutKey(): void
    {
        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('encryption_key');

        $this->broadcaster()->broadcast(['private-encrypted-a'], 'Tick');
    }

    /**
     * @return void
     */
    public function testAuthRejectsEncryptedChannelsWithoutKey(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1]);
        $broadcaster->registerChannel('private-encrypted-a', fn(): true => true);

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('encryption_key');

        $broadcaster->auth($this->authRequest(['private-encrypted-a'], ['id' => 1]));
    }

    /**
     * Auth omits the whisper topic when client events are disabled.
     *
     * @return void
     */
    public function testAuthOmitsWhisperGrantWhenClientEventsDisabled(): void
    {
        $broadcaster = $this->broadcaster(['client_events' => false]);
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1]);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-a'], ['id' => 1])));

        $this->assertArrayNotHasKey('whisper_topic', $body['channel_names'][0]);

        foreach ($this->tokenRequests[0]['grants'] as $grant) {
            foreach ($grant->topics as $topic) {
                $this->assertStringNotContainsString('whisper', is_string($topic) ? $topic : '');
            }
        }
    }

    /**
     * @return void
     */
    public function testAuthAndBroadcastHonorCustomTopicPrefix(): void
    {
        $broadcaster = $this->broadcaster(['topic_prefix' => 'https://app.test/hub/']);
        $broadcaster->registerUserResolver(fn(): array => ['id' => 1]);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $this->assertSame('https://app.test/hub/channel/private-a', $broadcaster->topic('private-a'));

        $broadcaster->broadcast(['private-a'], 'Tick');

        $this->assertSame(
            ['https://app.test/hub/channel/private-a'],
            $this->published[0]->getTopics(),
        );
    }

    /**
     * @return void
     */
    public function testTopicsEncodeChannelNamesIntoSingleSegment(): void
    {
        $broadcaster = $this->broadcaster();

        $this->assertSame(
            'https://crustum.cake/echo/channel/' . rawurlencode('orders/1'),
            $broadcaster->topic('orders/1'),
        );
    }

    /**
     * Bulk broadcast with empty array does nothing.
     *
     * @return void
     */
    public function testBulkBroadcastEmptyArrayDoesNothing(): void
    {
        $this->broadcaster()->bulkBroadcast([]);

        $this->assertCount(0, $this->published);
    }

    /**
     * Bulk broadcast groups public channels with same payload into one publish.
     *
     * @return void
     */
    public function testBulkBroadcastGroupsPublicChannelsByPayload(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'public-b', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'public-c', 'event' => 'Tick', 'data' => ['n' => 1]],
        ]);

        $this->assertCount(1, $this->published);
        $update = $this->published[0];
        $this->assertFalse($update->isPrivate());
        $this->assertCount(3, $update->getTopics());
        $this->assertContains($broadcaster->topic('public-a'), $update->getTopics());
        $this->assertContains($broadcaster->topic('public-b'), $update->getTopics());
        $this->assertContains($broadcaster->topic('public-c'), $update->getTopics());
    }

    /**
     * Bulk broadcast publishes private channels individually, so a private
     * update never discloses neighbouring channel names in its topics or
     * envelope.
     *
     * @return void
     */
    public function testBulkBroadcastPublishesPrivateChannelsIndividually(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'private-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'private-b', 'event' => 'Tick', 'data' => ['n' => 1]],
        ]);

        $this->assertCount(2, $this->published);

        $this->assertTrue($this->published[0]->isPrivate());
        $this->assertSame([$broadcaster->topic('private-a')], $this->published[0]->getTopics());
        $this->assertSame(['private-a'], $this->envelope($this->published[0])['channels']);

        $this->assertTrue($this->published[1]->isPrivate());
        $this->assertSame([$broadcaster->topic('private-b')], $this->published[1]->getTopics());
        $this->assertSame(['private-b'], $this->envelope($this->published[1])['channels']);
    }

    /**
     * Bulk broadcast publishes presence channels individually like other
     * guarded channels.
     *
     * @return void
     */
    public function testBulkBroadcastPublishesPresenceChannelsIndividually(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'presence-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'presence-b', 'event' => 'Tick', 'data' => ['n' => 1]],
        ]);

        $this->assertCount(2, $this->published);
        $this->assertSame([$broadcaster->topic('presence-a')], $this->published[0]->getTopics());
        $this->assertSame(['presence-a'], $this->envelope($this->published[0])['channels']);
        $this->assertSame(['presence-b'], $this->envelope($this->published[1])['channels']);
    }

    /**
     * Bulk broadcast sends separate publishes for different payloads.
     *
     * @return void
     */
    public function testBulkBroadcastSeparatesDifferentPayloads(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'public-b', 'event' => 'Tick', 'data' => ['n' => 2]],
        ]);

        $this->assertCount(2, $this->published);
        $this->assertSame(
            [$broadcaster->topic('public-a')],
            $this->published[0]->getTopics(),
        );
        $this->assertSame(
            [$broadcaster->topic('public-b')],
            $this->published[1]->getTopics(),
        );
    }

    /**
     * Bulk broadcast respects chunk size, splitting topics across publishes.
     *
     * @return void
     */
    public function testBulkBroadcastRespectsChunkSize(): void
    {
        $broadcaster = $this->broadcaster();
        $channels = array_map(fn($i): string => "public-{$i}", range(1, 5));
        $broadcasts = array_map(
            fn($ch): array => ['channel' => $ch, 'event' => 'Tick', 'data' => ['n' => 1]],
            $channels,
        );

        $broadcaster->bulkBroadcast($broadcasts, 2);

        $this->assertCount(3, $this->published);
        $this->assertCount(2, $this->published[0]->getTopics());
        $this->assertCount(2, $this->published[1]->getTopics());
        $this->assertCount(1, $this->published[2]->getTopics());
    }

    /**
     * Bulk broadcast sends encrypted channels individually.
     *
     * @return void
     */
    public function testBulkBroadcastSendsEncryptedChannelsIndividually(): void
    {
        if (!class_exists(JWEBuilder::class)) {
            $this->markTestSkipped('web-token/jwt-library is not installed.');
        }

        $broadcaster = $this->broadcaster([
            'encryption_key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);

        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'private-encrypted-a', 'event' => 'Tick', 'data' => ['n' => 1]],
        ]);

        $this->assertCount(2, $this->published);
        $this->assertFalse($this->published[0]->isPrivate());
        $this->assertTrue($this->published[1]->isPrivate());
    }

    /**
     * Bulk broadcast mixed public and private with same payload creates two publishes.
     *
     * @return void
     */
    public function testBulkBroadcastMixedPublicPrivateSeparatesByPrivacy(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'private-a', 'event' => 'Tick', 'data' => ['n' => 1]],
        ]);

        $this->assertCount(2, $this->published);
        $this->assertFalse($this->published[0]->isPrivate());
        $this->assertTrue($this->published[1]->isPrivate());
    }

    /**
     * Bulk broadcast keeps each item's socket exclusion in its envelope and
     * does not merge items that exclude different sockets.
     *
     * @return void
     */
    public function testBulkBroadcastKeepsSocketExclusionPerItem(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1], 'socket' => 'sock-1'],
            ['channel' => 'public-b', 'event' => 'Tick', 'data' => ['n' => 1], 'socket' => 'sock-2'],
        ]);

        $this->assertCount(2, $this->published);
        $this->assertSame(
            ['channels' => ['public-a'], 'event' => 'Tick', 'payload' => ['n' => 1], 'socket' => 'sock-1'],
            $this->envelope($this->published[0]),
        );
        $this->assertSame(
            ['channels' => ['public-b'], 'event' => 'Tick', 'payload' => ['n' => 1], 'socket' => 'sock-2'],
            $this->envelope($this->published[1]),
        );
    }

    /**
     * Bulk broadcast of an encrypted channel keeps the socket exclusion
     * inside the encrypted plaintext.
     *
     * @return void
     */
    public function testBulkBroadcastEncryptedChannelKeepsSocketInPlaintext(): void
    {
        if (!class_exists(JWEBuilder::class)) {
            $this->markTestSkipped('web-token/jwt-library is not installed.');
        }

        $key = str_repeat('k', 32);
        $broadcaster = $this->broadcaster([
            'encryption_key' => 'base64:' . base64_encode($key),
        ]);

        $broadcaster->bulkBroadcast([
            ['channel' => 'private-encrypted-a', 'event' => 'Tick', 'data' => ['n' => 1], 'socket' => 'sock-9'],
        ]);

        $this->assertCount(1, $this->published);
        $outer = $this->envelope($this->published[0]);
        $this->assertSame(['private-encrypted-a'], $outer['channels']);
        $this->assertArrayHasKey('data', $outer);

        $encrypter = new ChannelEncrypter($key);
        $jwe = (new CompactSerializer())->unserialize($outer['data']);
        $decrypter = new JWEDecrypter(new AlgorithmManager([new Dir(), new A256GCM()]));
        $result = $decrypter->decrypt(
            $jwe,
            new JWK($encrypter->channelJwk('private-encrypted-a')),
            0,
        );
        $this->assertTrue($result->isDecrypted());

        /** @var array<string, mixed> $plaintext */
        $plaintext = json_decode((string)$result->getJwe()->getPayload(), true);
        $this->assertSame('Tick', $plaintext['event']);
        $this->assertSame(['n' => 1], $plaintext['payload']);
        $this->assertSame('sock-9', $plaintext['socket']);
    }

    /**
     * Chunked bulk publishes list only the channels of their own chunk.
     *
     * @return void
     */
    public function testBulkBroadcastChunkEnvelopeListsOnlyItsChannels(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'public-b', 'event' => 'Tick', 'data' => ['n' => 1]],
            ['channel' => 'public-c', 'event' => 'Tick', 'data' => ['n' => 1]],
        ], 2);

        $this->assertCount(2, $this->published);
        $this->assertSame(['public-a', 'public-b'], $this->envelope($this->published[0])['channels']);
        $this->assertSame(['public-c'], $this->envelope($this->published[1])['channels']);
    }

    /**
     * Bulk broadcast wraps hub failures like single broadcast does.
     *
     * @return void
     */
    public function testBulkBroadcastWrapsHubExceptions(): void
    {
        $this->hub = Double::for(HubInterface::class);
        $this->hub->allows('getFactory')->returns($this->tokenFactory);
        $this->hub->allows('publish')->throws(new RuntimeException('hub down'));

        $broadcaster = $this->broadcaster();

        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('Mercure error: hub down.');

        $broadcaster->bulkBroadcast([
            ['channel' => 'public-a', 'event' => 'Tick', 'data' => ['n' => 1]],
        ]);
    }

    /**
     * Broadcast unwraps Channel objects keeping their wire prefixes.
     *
     * @return void
     */
    public function testBroadcastUnwrapsChannelObjectsPreservingPrefixes(): void
    {
        if (!class_exists(JWEBuilder::class)) {
            $this->markTestSkipped('web-token/jwt-library is not installed.');
        }

        $broadcaster = $this->broadcaster([
            'encryption_key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);

        $broadcaster->broadcast([
            new PrivateChannel('a'),
            new PresenceChannel('room'),
            new EncryptedPrivateChannel('secret'),
            new Channel('plain'),
        ], 'Tick', ['n' => 1]);

        $this->assertCount(4, $this->published);
        $topics = array_merge(...array_map(fn(Update $update): array => $update->getTopics(), $this->published));
        $this->assertContains($broadcaster->topic('plain'), $topics);
        $this->assertContains($broadcaster->topic('private-a'), $topics);
        $this->assertContains($broadcaster->topic('presence-room'), $topics);
        $this->assertContains($broadcaster->topic('private-encrypted-secret'), $topics);

        $byChannel = [];
        foreach ($this->published as $update) {
            $envelope = $this->envelope($update);
            $byChannel[$envelope['channels'][0]] = $envelope;
        }
        $this->assertSame(['n' => 1], $byChannel['plain']['payload']);
        $this->assertArrayHasKey('data', $byChannel['private-encrypted-secret']);
        $this->assertArrayNotHasKey('payload', $byChannel['private-encrypted-secret']);
    }

    /**
     * Auth passes pattern parameters to the channel callback.
     *
     * @return void
     */
    public function testAuthPassesPatternParametersToCallback(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel(
            'private-orders.{orderId}',
            fn($user, $orderId): bool => $orderId === '42',
        );

        $body = $this->authBody($broadcaster->auth(
            $this->authRequest(['private-orders.42', 'private-orders.7'], ['id' => 1]),
        ));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);
        $this->assertTrue($body['channel_names'][1]['denied']);
    }

    /**
     * Auth resolves a channel class handler with the bound model entity,
     * like the Pusher driver does.
     *
     * @return void
     */
    public function testAuthWithChannelClassResolvesModelEntity(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('private-orders.{order}', TestOrderChannel::class);

        $body = $this->authBody($broadcaster->auth(
            $this->authRequest(['private-orders.123'], new Entity(['id' => 1])),
        ));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);

        $topics = [];
        foreach ($this->tokenRequests[0]['grants'] as $grant) {
            foreach ($grant->topics as $topic) {
                $topics[] = is_string($topic) ? $topic : (string)json_encode($topic);
            }
        }
        $this->assertContains($broadcaster->topic('private-orders.123'), $topics);
    }

    /**
     * Auth falls back to the registered user resolver when the request
     * carries no identity attribute.
     *
     * @return void
     */
    public function testAuthUsesRegisteredUserResolverWithoutIdentity(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['id' => 5]);
        $broadcaster->registerChannel(
            'private-a',
            fn($user): bool => ($user['id'] ?? null) === 5,
        );

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-a'])));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);
        $this->assertSame('5', $this->tokenRequests[0]['claims']['sub'] ?? null);
    }

    /**
     * A presence callback returning `true` still yields user info built
     * from the resolved user, like the Pusher driver.
     *
     * @return void
     */
    public function testAuthPresenceTrueCallbackBuildsUserInfoFromUser(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('presence-room', fn(): true => true);

        $broadcaster->auth($this->authRequest(
            ['presence-room'],
            ['id' => 7, 'full_name' => 'Ada Lovelace'],
        ));

        $presenceGrant = null;
        foreach ($this->tokenRequests[0]['grants'] as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame('7', $presenceGrant->payload['user_id']);
        $this->assertSame(['id' => 7, 'name' => 'Ada Lovelace'], $presenceGrant->payload['user_info']);
    }

    /**
     * A channel callback returning an empty array denies access, like
     * the Pusher driver's truthiness check.
     *
     * @return void
     */
    public function testAuthDeniesCallbackReturningEmptyArray(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('private-a', fn(): array => []);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-a'], ['id' => 1])));

        $this->assertTrue($body['channel_names'][0]['denied']);
    }

    /**
     * A user resolver returning an empty array is treated as no user:
     * the channel is denied and no topic grant or `sub` claim is minted.
     *
     * @return void
     */
    public function testAuthDeniesEmptyArrayUserResolverWithoutIdentity(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => []);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-a'])));

        $this->assertTrue($body['channel_names'][0]['denied']);
        $this->assertSame([], $this->tokenRequests[0]['grants']);
        $this->assertArrayNotHasKey('sub', $this->tokenRequests[0]['claims']);
    }

    /**
     * An empty-array user resolver falls back to a valid request
     * identity instead of minting grants for an empty identity.
     *
     * @return void
     */
    public function testAuthFallsBackToIdentityWhenUserResolverReturnsEmptyArray(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => []);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-a'], ['id' => 7])));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);
        $this->assertSame('7', $this->tokenRequests[0]['claims']['sub'] ?? null);
    }

    /**
     * A user resolver array without an `id` is treated as no user and
     * denied when the request carries no identity.
     *
     * @return void
     */
    public function testAuthDeniesUserResolverArrayWithoutId(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerUserResolver(fn(): array => ['name' => 'x']);
        $broadcaster->registerChannel('private-a', fn(): true => true);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['private-a'])));

        $this->assertTrue($body['channel_names'][0]['denied']);
        $this->assertSame([], $this->tokenRequests[0]['grants']);
        $this->assertArrayNotHasKey('sub', $this->tokenRequests[0]['claims']);
    }

    /**
     * A presence channel with an `ArrayAccess` user (reached via the
     * request identity's original data) and a `true` callback grants
     * with the `ArrayAccess` id and formatted user info.
     *
     * @return void
     */
    public function testAuthPresenceWithArrayAccessUserBuildsFormattedUserInfo(): void
    {
        $user = new class (['id' => 11, 'full_name' => 'Ada Array']) implements ArrayAccess {
            /**
             * @param array<int|string, mixed> $data User payload
             */
            public function __construct(private array $data)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                return isset($this->data[$offset]);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->data[$offset] ?? null;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                if ($offset === null) {
                    $this->data[] = $value;
                } else {
                    $this->data[$offset] = $value;
                }
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->data[$offset]);
            }
        };

        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('presence-room', fn(): true => true);

        $body = $this->authBody($broadcaster->auth($this->authRequest(['presence-room'], $user)));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);

        $presenceGrant = null;
        foreach ($this->tokenRequests[0]['grants'] as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame('11', $presenceGrant->payload['user_id']);
        $this->assertSame(['id' => 11, 'name' => 'Ada Array'], $presenceGrant->payload['user_info']);
        $this->assertSame('11', $this->tokenRequests[0]['claims']['sub'] ?? null);
    }

    /**
     * A presence callback returning a truthy scalar other than `true`
     * still yields user info formatted from the resolved entity user,
     * not the scalar verbatim.
     *
     * @return void
     */
    public function testAuthPresenceTruthyScalarCallbackBuildsFormattedUserInfo(): void
    {
        $broadcaster = $this->broadcaster();
        $broadcaster->registerChannel('presence-room', fn(): int => 1);

        $body = $this->authBody($broadcaster->auth($this->authRequest(
            ['presence-room'],
            new Entity(['id' => 3, 'full_name' => 'Grace Hopper']),
        )));

        $this->assertArrayNotHasKey('denied', $body['channel_names'][0]);

        $presenceGrant = null;
        foreach ($this->tokenRequests[0]['grants'] as $grant) {
            if ($grant->payload !== null) {
                $presenceGrant = $grant;
            }
        }

        $this->assertNotNull($presenceGrant);
        $this->assertSame('3', $presenceGrant->payload['user_id']);
        $this->assertSame(['id' => 3, 'name' => 'Grace Hopper'], $presenceGrant->payload['user_info']);
    }
}
