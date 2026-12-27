# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.6.0]

### Fixed

- Mercure bulk broadcast keeps socket exclusion per item, chunk envelopes list only their own chunk's channels, and guarded (private/presence) channels are published individually. A private update no longer discloses neighbouring channel names in its topics or envelope
- Mercure authorization hardening: empty or unusable resolver users are denied instead of receiving grants, and presence grants carry `user_id`/`user_info` derived from the broadcast identifier
- Pusher presence data, user resolvers, authentication and socket handling in bulk broadcasts; the Pusher bulk batch contract honours chunk size and `bulk.max_batch_size`, with the default of 100 restored coherently across the facade, driver, interface, bulk job and config (hosted Pusher still requires `max_batch_size=10`, see docs)
- User resolver handling harmonized in `BaseBroadcaster` for all drivers: entity, `ArrayAccess`, array and identity resolvers normalize identically for channel authorization, presence and user authentication
- `BaseBroadcaster::resolveAuthenticatedUser()` normalizes entity resolvers into the array user-auth payload (broadcast identifier preferred) instead of raising a `TypeError`, falls back to the request identity, and returns null for unusable users
- Presence `user_info.id` now matches `user_id` (the broadcast identifier) instead of the raw `id` field when they differ
- Redis broadcaster now runs registered channel callbacks for private/presence authorization (previously any authenticated user was granted any guarded channel); a presence callback array becomes `user_info`, and guarded channels without a matching callback are denied like on the other drivers
- Channel-class callbacks registered on patterns without a model parameter throw a `BroadcastingException` (400) instead of a generic `Exception`

### Changed

- Bump `symfony/mercure` dev constraint to `^0.10.0` and widen runtime Symfony ranges (`routing`, `http-foundation`, `config`) to `^8.0`
- Raise `web-token/jwt-library` minimum to `^4.3` (suggest and dev) for end-to-end encrypted Mercure channels; deprecated `JWEBuilder::create()` and `JWEDecrypter::decryptUsingKey*()` usages removed
- Raise `pusher/pusher-php-server` minimum to `^7.2.1`
- Composer analysis scripts (`stan`, `stan-tests`, `stan-baseline`) now call `vendor/bin/phpstan` instead of `tools/phpstan`
- CI moved to the shared reusable test and cs-stan workflows

## [1.5.0]

### Added

- `Broadcasting.uniqueSkipped` event dispatched when a unique broadcast is skipped as a duplicate (`BroadcastingPlugin::EVENT_UNIQUE_SKIPPED`, with job class, event name, channels, payload, and connection in the event data)
- `QueueAdapterInterface::isDuplicate()` probe so queue backends can report a pending duplicate without enqueueing

### Fixed

- Pusher `broadcast()` triggers each `private-encrypted-` channel with its own `trigger()` call while plain channels keep the 100-channel batching
- Pusher `auth()` rejects a non-string `channel_name` with a 403 (`InvalidChannelException::unauthorized`) instead of fataling

### Changed

- Test suite moved from PHPUnit mocks to `jasonmccreary/double` (`^1.1`)

## [1.4.2]

### Added

- `async` Mercure connection option (`MERCURE_ASYNC`): Mercure events broadcast synchronously by default; `async: true` restores queueing for queueable events
- `UniqueFor` event attribute plus `UniqueBroadcastJob::resolveUniqueFor()`: uniqueness lifetime resolves from `uniqueFor()` method, `UniqueFor` attribute (including inherited), or child `$uniqueFor` property, and is carried in unique job data
- `MercureBroadcaster::isAsync()` and relative hub `url` / `public_url` resolution against `App.fullBaseUrl`
- `encryption_master_key_base64` Pusher option for end-to-end encrypted private channels

### Fixed

- Resolving the Mercure broadcaster without a `url` no longer fails outside FrankenPHP (e.g. in the CLI); publishing through the built-in hub from another process fails at broadcast time, pointing at the missing `url` option
- `async: true` without a `url` fails at resolve time, as queue workers publish over HTTP

### Documentation

- Document FrankenPHP's built-in hub and synchronous Mercure broadcasting (`MERCURE_ASYNC`)
- Document Pusher end-to-end encrypted private channels (`encryption_master_key_base64`, `EncryptedPrivateChannel`, `Echo.encryptedPrivate`, `pusher-js/with-encryption`)
- Encrypted channels section renamed to Encrypted Private Channels (old anchor kept)

## [1.4.0]

### Added

- `MercureBroadcaster` for Server-Sent Events broadcasting through a Mercure hub with topic-based delivery, authorization cookie minting, and per-channel grants
- `MercureHubFactory` for hub configuration, `CachingTokenProvider` for JWT caching, `ChannelEncrypter` for JWE payload encryption
- End-to-end encrypted private channels (`private-encrypted-`) with JWK exchange during authorization
- `deleteWhenMissingModels` flag on `BroadcastJob` to control requeue vs discard behavior when entities are missing
- `EncryptedPrivateChannel` accepts `Channel` objects in addition to string names
- `Broadcasting::bulk()` / `Broadcasting::queueBulk()` for personalized multi-channel fan-out; `BulkBroadcastJob` for chunked queue processing
- `BroadcasterInterface::bulkBroadcast()` with shared normalize helpers on `BaseBroadcaster`; `PusherBroadcaster` uses `triggerBatch` (default chunk 100, configurable via `bulk.max_batch_size`)
- `RedisBroadcaster::bulkBroadcast()` publishes personalized channel/message pairs in one Lua `eval` per chunk
- `LogBroadcaster::bulkBroadcast()` writes a single summary log line for the batch
- TestSuite helpers for bulk queue assertions (`assertBulkBroadcastQueued*`, `getQueuedBulkBroadcastJobs` / `Items`)
- Composer `suggest` section declaring optional Mercure and hash dependencies

### Changed

- Exclude tooling files from Composer dist archives

### Removed

- Obsolete rector rules

### Documentation

- Document Mercure driver installation, configuration, and client-side EventSource setup
- Document end-to-end encrypted private channels with JWK exchange
- Document `deleteWhenMissingModels` flag on broadcast jobs

## [1.3.0]

### Added

- Event hooks for enriching broadcast payloads via `BroadcastableInterface::broadcastWith()` callback

## [1.2.1]

### Added

- Default connection fallback uses `Broadcasting.default ?? 'null'` when the `default` connection is missing (PHP 8.5-safe; Laravel `#59269`)

### Changed

- Drop unused `firebase/php-jwt` requirement so Composer installs are not blocked by advisory PKSA-y2cr-5h3j-g3ys (CVE-2025-45769); the package was not used in plugin code
- Extract `handleBroadcasterBuildFailure()` from `_buildBroadcaster()` (behavior unchanged)

### Documentation

- Document CSRF skip for `/broadcasting/auth` and `/broadcasting/user-auth` (`skipCheckCallback` or scoped middleware) when CSRF is enabled globally

## [1.2.0]

### Added

- `Broadcasting::bulk()` / `queueBulk()` for personalized multi-channel fan-out; `BulkBroadcastJob` for chunked queue processing
- `BroadcasterInterface::bulkBroadcast()` with shared normalize helpers on `BaseBroadcaster`; `PusherBroadcaster` uses `triggerBatch` (default chunk 100, configurable via `bulk.max_batch_size`)
- `RedisBroadcaster::bulkBroadcast()` publishes personalized channel/message pairs in one Lua `eval` per chunk
- `LogBroadcaster::bulkBroadcast()` writes a single summary log line for the batch
- TestSuite helpers for bulk queue assertions (`assertBulkBroadcastQueued*`, `getQueuedBulkBroadcastJobs` / `Items`)
- Optional JSONP responses for Pusher channel auth when `jsonp` is enabled on the connection (`allowJsonp`); auth controller passes through `Response` bodies
- `UniqueBroadcastJob` with Cake Queue uniqueness (`$shouldBeUnique`); fluent `PendingBroadcast::unique()` and optional event `broadcastUnique()` / `broadcastUniqueKey()`
- `uniqueCache` documentation on the broadcasting queue connection config
- Broadcaster creation errors wrap the original failure with the connection name when `fallback` is `false`
- Integration tests for facade/send/queue paths and fluent `PendingBroadcast` APIs
- Unique-job dedupe simulation in `TestQueueAdapter`

### Changed

- Queue name resolution uses a dedicated `resolveBroadcastQueue()` helper

### Fixed

- Pusher auth JSONP wrapping when the client sends a `callback` query parameter and JSONP is allowed

### Documentation

- Document manual `/broadcasting/auth` route registration when plugin routes are not loaded
- Document Echo React/Vue `useConnectionStatus` hook and status values
- Document Echo `stopListeningForNotification` for notification channels

## [1.1.0]

### Added

- `BroadcastingTrait` for table classes to provide broadcasting functionality
- `BroadcastingTraitInterface` for type-safe broadcasting method contracts
- `TestQueueAdapter` for testing queued broadcasts in test suites
- Queue assertion methods to `BroadcastingTrait` test helper (`assertBroadcastQueued`, `assertBroadcastQueuedToChannel`, `assertNoBroadcastsQueued`, etc.)
- Comprehensive test suite for `BroadcastingTrait` with full coverage

### Changed

- **BREAKING**: `BroadcastingBehavior` now requires tables to use `BroadcastingTrait` and implement `BroadcastingTraitInterface`
- Broadcasting logic moved from `BroadcastingBehavior` to `BroadcastingTrait` for better separation of concerns
- Updated PHPUnit from 10.5 to 12.5

## [1.0.3]

### Fixed

- Safe channel registration during bootstrap when broadcaster not yet initialized

## [1.0.2]

### Added

- Channels file loading during plugin bootstrap
- Optional broadcast message logging with `Broadcasting.log` configuration

### Changed

- Broadcaster configuration now uses `className` instead of `driver` (BREAKING)

## [1.0.1]

### Added

- Plugin manifest integration for automated configuration installation
- `manifest()` method to `BroadcastingPlugin` implementing `ManifestInterface`
- Automatic installation of `config/broadcasting.php` configuration file
- Automatic installation of `config/channels.php` file from example template
- Automatic bootstrap file configuration loading
- GitHub star repository prompt support

### Changed

- Plugin now uses manifest system for configuration setup
- Configuration files are installed via `bin/cake manifest install --plugin Crustum/Broadcasting`

## [1.0.0]

### Added

- Core broadcasting system for WebSocket-based real-time event broadcasting with support for public, private, presence, and encrypted private channels
- Multiple broadcaster drivers (Pusher Channels, Redis, Log, Null) with queue adapter system for async broadcasting
- Channel authorization system with callbacks and channel classes, plus authentication controller and routes
- Model broadcasting behavior for automatic entity event broadcasting, with conditional and queueable interfaces
- Testing utilities with BroadcastingTrait for comprehensive test assertions
