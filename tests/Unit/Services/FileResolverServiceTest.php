<?php

use Fleetbase\Models\File;
use Fleetbase\Services\FileResolverService;
use Fleetbase\Support\SafeRemoteFetch;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FileResolverLogFake
{
    public array $entries = [];

    public function warning(string $message, array $context = []): void
    {
        $this->entries[] = ['warning', $message, $context];
    }

    public function error(string $message, array $context = []): void
    {
        $this->entries[] = ['error', $message, $context];
    }
}

function file_resolver_fixtures(): Capsule
{
    EloquentModel::clearBootedModels();
    EloquentModel::unsetEventDispatcher();

    $storageRoot = storage_path('file-resolver');
    $connection  = [
        'driver'   => 'sqlite',
        'database' => ':memory:',
        'prefix'   => '',
    ];

    $container = bind_test_container([
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'filesystems.default'        => 'testing',
        'filesystems.disks.testing'  => [
            'driver' => 'local',
            'root'   => $storageRoot,
            'url'    => 'http://fleetbase.test/storage',
        ],
        'filesystems.disks.s3.bucket' => 'fallback-bucket',
        'fleetbase.connection.db'     => 'mysql',
        'fleetbase.file_resolver'     => [],
    ]);
    $container->instance(HttpFactory::class, new HttpFactory());

    $filesystem = new FilesystemManager($container);
    $container->instance('filesystem', $filesystem);
    $container->instance(FilesystemFactory::class, $filesystem);
    Facade::clearResolvedInstances();

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    EloquentModel::unsetEventDispatcher();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->dropIfExists('files');
    $schema->create('files', function ($table) {
        $table->increments('id');
        $table->string('uuid')->nullable()->unique();
        $table->string('public_id')->nullable()->index();
        $table->string('company_uuid')->nullable()->index();
        $table->string('uploader_uuid')->nullable();
        $table->string('subject_uuid')->nullable();
        $table->string('subject_type')->nullable();
        $table->string('disk')->nullable();
        $table->longText('path')->nullable();
        $table->string('bucket')->nullable();
        $table->string('folder')->nullable();
        $table->text('meta')->nullable();
        $table->string('etag')->nullable();
        $table->string('original_filename')->nullable();
        $table->string('type')->nullable();
        $table->string('content_type')->nullable();
        $table->integer('file_size')->nullable();
        $table->string('slug')->nullable();
        $table->string('caption')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamp('created_at')->nullable();
        $table->timestamp('updated_at')->nullable();
    });

    session()->flush();
    session([
        'company' => 'company-1',
        'user'    => 'user-1',
    ]);

    return $capsule;
}

function file_resolver_upload(string $contents = 'avatar'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'fleetbase-upload-');
    file_put_contents($path, $contents);

    return new UploadedFile($path, 'avatar.png', 'image/png', null, true);
}

function file_resolver_png(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lvS1WQAAAABJRU5ErkJggg==');
}

function file_resolver_gif(): string
{
    return base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
}

/**
 * Fake DNS and HTTP for remote URL tests: no request ever leaves the process.
 * Returns a recorder holding every request sent, with its Guzzle options.
 */
function file_resolver_fake_remote(array $responses = []): ArrayObject
{
    SafeRemoteFetch::resolveUsing(fn (string $host) => [
        'cdn.fleetbase.test'    => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        'rebind.fleetbase.test' => ['10.1.2.3'],
        'mixed.fleetbase.test'  => ['93.184.216.34', '169.254.169.254'],
    ][$host] ?? []);

    $sent = new ArrayObject();
    Http::fake(function ($request, $options) use ($responses, $sent) {
        $sent->append(['url' => $request->url(), 'options' => $options]);
        $response = $responses[$request->url()] ?? Http::response(file_resolver_png(), 200, ['Content-Type' => 'image/png']);

        return $response instanceof Closure ? $response() : $response;
    });

    return $sent;
}

afterEach(function () {
    // drop this file's DNS and HTTP fakes so they never answer for later test files
    SafeRemoteFetch::resolveUsing(null);
    Illuminate\Container\Container::getInstance()->instance(HttpFactory::class, new HttpFactory());
    session()->flush();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('file resolver stores uploaded files and records session ownership metadata', function () {
    file_resolver_fixtures();
    $upload = file_resolver_upload(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAoMBgBzq7oQAAAAASUVORK5CYII='));

    $file = (new FileResolverService())->resolve($upload, 'avatars/');

    expect($file)->toBeInstanceOf(File::class)
        ->and($file->company_uuid)->toBe('company-1')
        ->and($file->uploader_uuid)->toBe('user-1')
        ->and($file->disk)->toBe('testing')
        ->and($file->path)->toStartWith('avatars/')
        ->and($file->path)->toEndWith('.png')
        ->and($file->original_filename)->toBe('avatar.png')
        ->and($file->content_type)->toBe('image/png')
        ->and($file->file_size)->toBe($upload->getSize());

    expect(Storage::disk('testing')->exists($file->path))->toBeTrue();
});

test('file resolver persists base64 image data to the configured disk', function () {
    file_resolver_fixtures();
    $payload = 'data:image/png;base64,' . base64_encode('image-body');

    $file = (new FileResolverService())->resolve($payload, 'inline-images/');

    expect($file)->toBeInstanceOf(File::class)
        ->and($file->company_uuid)->toBe('company-1')
        ->and($file->uploader_uuid)->toBe('user-1')
        ->and($file->disk)->toBe('testing')
        ->and($file->path)->toStartWith('inline-images/')
        ->and($file->original_filename)->toEndWith('.png')
        ->and($file->content_type)->toBe('image/png')
        ->and($file->file_size)->toBe(strlen('image-body'))
        ->and(Storage::disk('testing')->get($file->path))->toBe('image-body');
});

test('file resolver resolves public ids only within the active company session', function () {
    $capsule = file_resolver_fixtures();
    $capsule->getConnection('mysql')->table('files')->insert([
        [
            'uuid'              => 'file-1',
            'public_id'         => 'file_1234567890',
            'company_uuid'      => 'company-1',
            'disk'              => 'testing',
            'path'              => 'avatars/owned.png',
            'original_filename' => 'owned.png',
        ],
        [
            'uuid'              => 'file-2',
            'public_id'         => 'file_0987654321',
            'company_uuid'      => 'company-2',
            'disk'              => 'testing',
            'path'              => 'avatars/foreign.png',
            'original_filename' => 'foreign.png',
        ],
    ]);

    $resolver = new FileResolverService();

    expect($resolver->resolve('file_1234567890'))->toBeInstanceOf(File::class)
        ->and($resolver->resolve('file_1234567890')->uuid)->toBe('file-1')
        ->and($resolver->resolve('file_0987654321'))->toBeNull();
});

test('file resolver stores a public remote image with a server-chosen extension and content type', function () {
    file_resolver_fixtures();
    $sent = file_resolver_fake_remote([
        // upstream claims JPEG and the URL claims PHP; the bytes are a PNG
        'https://cdn.fleetbase.test/assets/avatar.php' => Http::response(file_resolver_png(), 200, [
            'Content-Type' => 'image/jpeg',
        ]),
    ]);

    $file = (new FileResolverService())->resolve('https://cdn.fleetbase.test/assets/avatar.php', 'downloads/');

    expect($file)->toBeInstanceOf(File::class)
        ->and($file->company_uuid)->toBe('company-1')
        ->and($file->uploader_uuid)->toBe('user-1')
        ->and($file->disk)->toBe('testing')
        ->and($file->path)->toStartWith('downloads/')
        ->and($file->path)->toEndWith('.png')
        ->and($file->path)->not->toContain('avatar.php')
        ->and($file->original_filename)->toBe('avatar.png')
        ->and($file->content_type)->toBe('image/png')
        ->and($file->file_size)->toEqual(strlen(file_resolver_png()))
        ->and(Storage::disk('testing')->get($file->path))->toBe(file_resolver_png());

    // the connection is pinned to the vetted address and redirects are not auto-followed
    expect($sent->getArrayCopy())->toHaveCount(1)
        ->and($sent[0]['url'])->toBe('https://cdn.fleetbase.test/assets/avatar.php')
        ->and($sent[0]['options']['allow_redirects'])->toBeFalse()
        ->and($sent[0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['cdn.fleetbase.test:443:93.184.216.34']);
});

test('file resolver refuses remote urls pointing at private local or metadata addresses', function (string $url) {
    file_resolver_fixtures();
    $logger = new FileResolverLogFake();
    Log::swap($logger);
    $sent = file_resolver_fake_remote();

    expect((new FileResolverService())->resolve($url, 'downloads/'))->toBeNull()
        ->and($sent->getArrayCopy())->toBeEmpty()
        ->and($logger->entries[0][0])->toBe('warning')
        ->and($logger->entries[0][1])->toBe('Refused to download file from URL')
        ->and($logger->entries[0][2]['url'])->toBe($url);
})->with([
    'aws metadata'             => ['http://169.254.169.254/latest/meta-data/iam/security-credentials/'],
    'loopback'                 => ['http://127.0.0.1/avatar.png'],
    'private 10'               => ['http://10.0.0.5/avatar.png'],
    'private 172'              => ['https://172.16.4.2/avatar.png'],
    'private 192'              => ['https://192.168.1.1/avatar.png'],
    'cgnat'                    => ['https://100.64.0.1/avatar.png'],
    'unspecified'              => ['http://0.0.0.0/avatar.png'],
    'localhost'                => ['http://localhost/avatar.png'],
    'google metadata name'     => ['http://metadata.google.internal/computeMetadata/v1/'],
    'internal name'            => ['http://api.cluster.internal/avatar.png'],
    'ipv6 loopback'            => ['http://[::1]/avatar.png'],
    'ipv6 aws metadata'        => ['http://[fd00:ec2::254]/latest/meta-data/'],
    'ipv6 unique local'        => ['http://[fc00::1]/avatar.png'],
    'ipv6 link local'          => ['http://[fe80::1]/avatar.png'],
    'ipv4-mapped loopback'     => ['http://[::ffff:127.0.0.1]/avatar.png'],
    'ipv4-mapped metadata'     => ['http://[::ffff:a9fe:a9fe]/latest/meta-data/'],
    'decimal ip shorthand'     => ['http://2130706433/avatar.png'],
    'host resolving private'   => ['https://rebind.fleetbase.test/avatar.png'],
    'host with mixed answers'  => ['https://mixed.fleetbase.test/avatar.png'],
    'non standard port'        => ['https://cdn.fleetbase.test:8443/avatar.png'],
    'credentials in url'       => ['https://user:pass@cdn.fleetbase.test/avatar.png'],
]);

test('file resolver refuses redirects to private addresses and redirect chains over the limit', function () {
    file_resolver_fixtures();
    $logger = new FileResolverLogFake();
    Log::swap($logger);
    $sent = file_resolver_fake_remote([
        'https://cdn.fleetbase.test/to-metadata.png' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        'https://cdn.fleetbase.test/r1.png'          => Http::response('', 301, ['Location' => '/r2.png']),
        'https://cdn.fleetbase.test/r2.png'          => Http::response('', 302, ['Location' => 'https://cdn.fleetbase.test/r3.png']),
        'https://cdn.fleetbase.test/r3.png'          => Http::response('', 307, ['Location' => '/r4.png']),
        'https://cdn.fleetbase.test/r4.png'          => Http::response('', 308, ['Location' => '/final.png']),
        'https://cdn.fleetbase.test/hop.png'         => Http::response('', 302, ['Location' => '/final.png']),
        'https://cdn.fleetbase.test/final.png'       => Http::response(file_resolver_png(), 200, ['Content-Type' => 'image/png']),
    ]);

    $resolver = new FileResolverService();

    expect($resolver->resolve('https://cdn.fleetbase.test/to-metadata.png'))->toBeNull()
        ->and(collect($sent->getArrayCopy())->pluck('url')->all())->not->toContain('http://169.254.169.254/latest/meta-data/')
        ->and($logger->entries[0][2]['reason'])->toContain('169.254.169.254');

    expect($resolver->resolve('https://cdn.fleetbase.test/r1.png'))->toBeNull()
        ->and($logger->entries[1][2]['reason'])->toBe('The URL redirected more than 3 times.')
        ->and(collect($sent->getArrayCopy())->pluck('url')->all())->not->toContain('https://cdn.fleetbase.test/final.png');

    // a short vetted redirect is still followed
    expect($resolver->resolve('https://cdn.fleetbase.test/hop.png'))->toBeInstanceOf(File::class);
});

test('file resolver refuses oversize and non image remote bodies', function () {
    file_resolver_fixtures();
    config(['fleetbase.file_resolver.max_bytes' => 1024]);
    $logger = new FileResolverLogFake();
    Log::swap($logger);
    file_resolver_fake_remote([
        'https://cdn.fleetbase.test/huge.png'      => Http::response(str_repeat('A', 4096), 200, ['Content-Type' => 'image/png']),
        'https://cdn.fleetbase.test/huge-lies.png' => Http::response(str_repeat('A', 4096), 200, ['Content-Type' => 'image/png', 'Content-Length' => '10']),
        'https://cdn.fleetbase.test/page.png'      => Http::response('<html>internal dashboard</html>', 200, ['Content-Type' => 'image/png']),
        'https://cdn.fleetbase.test/svg.png'       => Http::response('<svg xmlns="http://www.w3.org/2000/svg"/>', 200, ['Content-Type' => 'image/svg+xml']),
        'https://cdn.fleetbase.test/real.json'     => Http::response(file_resolver_png(), 200, ['Content-Type' => 'application/json']),
        'https://cdn.fleetbase.test/invoice.pdf'   => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
    ]);

    $resolver    = new FileResolverService();
    $storedFiles = count(Storage::disk('testing')->allFiles());

    expect($resolver->resolve('https://cdn.fleetbase.test/huge.png'))->toBeNull()
        ->and($resolver->resolve('https://cdn.fleetbase.test/huge-lies.png'))->toBeNull()
        ->and($resolver->resolve('https://cdn.fleetbase.test/page.png'))->toBeNull()
        ->and($resolver->resolve('https://cdn.fleetbase.test/svg.png'))->toBeNull()
        ->and($resolver->resolve('https://cdn.fleetbase.test/real.json'))->toBeNull()
        ->and($resolver->resolve('https://cdn.fleetbase.test/invoice.pdf'))->toBeNull()
        ->and(collect($logger->entries)->pluck(2)->pluck('reason')->all())->toBe([
            'The file is larger than the 1024 byte limit.',
            'The file is larger than the 1024 byte limit.',
            'The URL did not return a supported image (JPEG, PNG, GIF, WebP, BMP or AVIF).',
            'The URL did not return a supported image (JPEG, PNG, GIF, WebP, BMP or AVIF).',
            'The URL did not return an image (Content-Type: application/json).',
            'The URL did not return an image (Content-Type: application/pdf).',
        ])
        ->and(Storage::disk('testing')->allFiles())->toHaveCount($storedFiles);
});

test('file resolver refuses every remote url when remote downloads are turned off', function () {
    file_resolver_fixtures();
    config(['fleetbase.file_resolver.allow_remote_urls' => false]);
    $logger = new FileResolverLogFake();
    Log::swap($logger);
    $sent = file_resolver_fake_remote();

    expect((new FileResolverService())->resolve('https://cdn.fleetbase.test/avatar.png'))->toBeNull()
        ->and($sent->getArrayCopy())->toBeEmpty()
        ->and($logger->entries[0][2]['reason'])->toContain('allow_remote_urls');
});

test('file resolver returns null for failed urls unsupported inputs and filters many results', function () {
    file_resolver_fixtures();
    file_resolver_fake_remote([
        'https://cdn.fleetbase.test/missing.png'  => Http::response('missing', 404),
        'https://cdn.fleetbase.test/assets/photo' => Http::response(file_resolver_gif(), 200, [
            'Content-Type' => 'image/gif',
        ]),
    ]);

    $resolver = new FileResolverService();
    $resolved = $resolver->resolveMany([
        'https://cdn.fleetbase.test/missing.png',
        'https://cdn.fleetbase.test/assets/photo',
        ['not-a-supported-input'],
        'not-a-url-or-file-id',
    ], 'remote/');

    expect($resolver->resolve('https://cdn.fleetbase.test/missing.png'))->toBeNull()
        ->and($resolver->resolve(['not-a-supported-input']))->toBeNull()
        ->and($resolved)->toHaveCount(1)
        ->and($resolved[0])->toBeInstanceOf(File::class)
        ->and($resolved[0]->path)->toStartWith('remote/')
        ->and($resolved[0]->path)->toEndWith('.gif')
        ->and($resolved[0]->original_filename)->toBe('photo.gif')
        ->and($resolved[0]->content_type)->toBe('image/gif')
        ->and($resolved[0]->file_size)->toEqual(strlen(file_resolver_gif()));
});

test('file resolver logs remote download exceptions and attaches resolved file ids', function () {
    $capsule = file_resolver_fixtures();
    $logger  = new FileResolverLogFake();
    Log::swap($logger);
    file_resolver_fake_remote([
        'https://cdn.fleetbase.test/network-error.png' => fn () => throw new RuntimeException('network unavailable'),
    ]);

    $resolver = new FileResolverService();

    expect($resolver->resolve('https://cdn.fleetbase.test/network-error.png'))->toBeNull()
        ->and($logger->entries[0][0])->toBe('error')
        ->and($logger->entries[0][1])->toBe('Failed to download file from URL')
        ->and($logger->entries[0][2]['url'])->toBe('https://cdn.fleetbase.test/network-error.png')
        ->and($logger->entries[0][2]['error'])->toBe('network unavailable');

    $capsule->getConnection('mysql')->table('files')->insert([
        'uuid'              => 'file-attach',
        'public_id'         => 'file_1234567899',
        'company_uuid'      => 'company-1',
        'disk'              => 'testing',
        'path'              => 'attachments/pod.png',
        'original_filename' => 'pod.png',
    ]);

    $model = new class {
        public ?string $pod_uuid = null;
    };

    expect($resolver->resolveAndAttach('file_1234567899', $model, 'pod_uuid'))->toBeTrue()
        ->and($model->pod_uuid)->toBe('file-attach')
        ->and($resolver->resolveAndAttach('not-a-file', $model, 'pod_uuid'))->toBeFalse()
        ->and($resolver->resolveAndAttach('file_1234567899', null, 'pod_uuid'))->toBeFalse();
});
