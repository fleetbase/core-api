<?php

use Fleetbase\Http\Controllers\Internal\v1\AdminMailPreviewController;
use Fleetbase\Mail\VerificationMail;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Support\CoreMailPreviews;
use Fleetbase\Support\MailPreviews;
use Fleetbase\Support\MailSamples;
use Fleetbase\Support\Utils;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// The host app's helper; the test harness has none. ApnChannelTest declares the same one, and a full
// run keeps whichever file is loaded first, so both record to the same place.
if (!function_exists('report')) {
    function report($exception): void
    {
        $GLOBALS['apn_channel_reported'][] = $exception;
    }
}

class MailPreviewSampleMail extends Mailable
{
    public function __construct(public string $body)
    {
    }

    public function render()
    {
        $this->subject('Sample subject')->from('ops@example.test', 'Operations');

        return $this->body;
    }
}

class MailPreviewSampleMessage extends Illuminate\Notifications\Messages\MailMessage
{
    public function render()
    {
        return implode(' ', $this->introLines);
    }
}

class MailPreviewSampleNotification extends Notification
{
    public function toMail($notifiable)
    {
        return (new MailPreviewSampleMessage())->line('For ' . $notifiable->name);
    }
}

beforeEach(function () {
    $container = bind_test_container([
        'app.name'                    => 'Fleetbase',
        'mail.from.address'           => 'hello@example.test',
        'mail.from.name'              => 'Fleetbase',
        'fleetbase.connection.db'     => 'mysql',
        'fleetbase.console.host'      => 'console.example.test',
        'fleetbase.console.secure'    => true,
        'fleetbase.console.subdomain' => null,
    ]);
    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'mysql');
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    DB::clearResolvedInstance('db');
    Model::setConnectionResolver($capsule->getDatabaseManager());
    $capsule->getConnection('mysql')->statement('create table notes (body text)');
    MailPreviews::flush();
});

afterEach(function () {
    unset($GLOBALS['apn_channel_reported']);
    MailPreviews::flush();
});

test('a registered email renders from its sample, with its own subject and sender', function () {
    MailPreviews::register('Fleet-Ops', [[
        'class'  => MailPreviewSampleMail::class,
        'name'   => 'Order sent',
        'group'  => 'Orders',
        'sent'   => 'When an order is sent',
        'to'     => 'The customer',
        'sample' => fn () => new MailPreviewSampleMail('<p>Hello</p>'),
    ]]);

    expect(MailPreviews::has('fleet-ops-order-sent'))->toBeTrue()
        ->and(MailPreviews::has('fleet-ops-other'))->toBeFalse()
        ->and(MailPreviews::render('fleet-ops-order-sent'))->toMatchArray([
            'id'      => 'fleet-ops-order-sent',
            'package' => 'Fleet-Ops',
            'group'   => 'Orders',
            'sent'    => 'When an order is sent',
            'to'      => 'The customer',
            'subject' => 'Sample subject',
            'from'    => 'Operations <ops@example.test>',
            'html'    => '<p>Hello</p>',
        ]);
});

test('a notification is rendered for the person its sample names, else the sample user', function () {
    MailPreviews::register('Core', [
        ['class' => MailPreviewSampleNotification::class, 'name' => 'Default', 'sample' => fn () => new MailPreviewSampleNotification()],
        ['class' => MailPreviewSampleNotification::class, 'name' => 'Named', 'sample' => fn () => [new MailPreviewSampleNotification(), MailSamples::user(['name' => 'Sam Okafor'])]],
    ]);

    expect(MailPreviews::render('core-default'))->toMatchArray([
        'html'    => 'For Maya Chen',
        'subject' => 'Mail Preview Sample Notification',
        'from'    => 'Fleetbase <hello@example.test>',
        'group'   => 'General',
    ])->and(MailPreviews::render('core-named')['html'])->toBe('For Sam Okafor');
});

test('whatever an email writes while it renders is rolled back, also when it fails', function () {
    $write = function () {
        DB::connection('mysql')->table('notes')->insert(['body' => 'left behind']);
    };
    MailPreviews::register('Core', [
        ['class' => MailPreviewSampleMail::class, 'name' => 'Writes', 'sample' => function () use ($write) {
            $write();

            return new MailPreviewSampleMail('ok');
        }],
        ['class' => MailPreviewSampleMail::class, 'name' => 'Fails', 'sample' => function () use ($write) {
            $write();
            throw new RuntimeException('no view');
        }],
    ]);

    MailPreviews::render('core-writes');
    expect(fn () => MailPreviews::render('core-fails'))->toThrow(RuntimeException::class, 'no view')
        ->and(DB::connection('mysql')->table('notes')->count())->toBe(0)
        ->and(DB::connection('mysql')->transactionLevel())->toBe(0);
});

test('the endpoint lists the emails, and says why one is missing or fails', function () {
    $GLOBALS['apn_channel_reported'] = [];
    MailPreviews::register('Core', [
        ['class' => MailPreviewSampleMail::class, 'name' => 'Works', 'sample' => fn () => new MailPreviewSampleMail('ok')],
        ['class' => MailPreviewSampleMail::class, 'name' => 'Fails', 'sample' => fn () => throw new RuntimeException('no view')],
    ]);
    $controller = new AdminMailPreviewController();

    expect(array_column($controller->index()->getData(true)['emails'], 'id'))->toContain('core-works', 'core-fails')
        ->and($controller->show('core-works')->getData(true)['email']['html'])->toBe('ok')
        ->and($controller->show('core-unknown')->getStatusCode())->toBe(404)
        ->and($controller->show('core-fails')->getStatusCode())->toBe(422)
        ->and(json_encode($controller->show('core-unknown')->getData(true)))->toContain('no preview')
        ->and($GLOBALS['apn_channel_reported'])->toHaveCount(1)
        ->and($GLOBALS['apn_channel_reported'][0]->getMessage())->toBe('no view');
});

test('every email core can send has a preview', function () {
    CoreMailPreviews::register();
    $registered = array_column(MailPreviews::all(), 'class');
    $missing    = [];

    foreach (['Mail', 'Notifications'] as $folder) {
        foreach (glob(dirname(__DIR__, 3) . "/src/{$folder}/*.php") as $file) {
            $class   = "Fleetbase\\{$folder}\\" . basename($file, '.php');
            $isEmail = !(new ReflectionClass($class))->isAbstract() && (is_subclass_of($class, Mailable::class) || method_exists($class, 'toMail'));
            if ($isEmail && !in_array($class, $registered, true)) {
                $missing[] = $class;
            }
        }
    }

    expect($missing)->toBe([])
        ->and($registered)->toContain(VerificationMail::class);
});

test('the samples are one unsaved cast of people', function () {
    $user = MailSamples::user();

    expect($user)->toBeInstanceOf(User::class)
        ->and($user->exists)->toBeFalse()
        ->and($user->company)->toBeInstanceOf(Company::class)
        ->and($user->company->owner->name)->toBe('Maya Chen')
        ->and(MailSamples::company(['name' => 'Other'])->name)->toBe('Other')
        ->and(MailSamples::verificationCode()->subject->email)->toBe($user->email)
        ->and(MailSamples::invite()->createdBy->name)->toBe('Maya Chen');
});

test('every core sample builds', function () {
    CoreMailPreviews::register();
    $registered = (new ReflectionProperty(MailPreviews::class, 'registered'))->getValue();

    foreach ($registered as $id => $email) {
        $sample  = $email['sample']();
        $message = is_array($sample) ? $sample[0] : $sample;
        expect($message instanceof Mailable || $message instanceof Notification)->toBeTrue($id);
    }
});

test('the sample company and user can be real rows for emails that look them up', function () {
    $schema = Model::getConnectionResolver()->connection('mysql')->getSchemaBuilder();
    $schema->create('companies', function ($table) {
        foreach (['uuid', 'public_id', 'name', 'owner_uuid', 'country', 'timezone', 'created_at', 'updated_at', 'deleted_at'] as $column) {
            $table->string($column)->nullable();
        }
    });
    $schema->create('users', function ($table) {
        foreach (['uuid', 'public_id', 'company_uuid', 'name', 'email', 'phone', 'timezone', 'created_at', 'updated_at', 'deleted_at'] as $column) {
            $table->string($column)->nullable();
        }
    });

    MailSamples::storedCompany();
    MailSamples::storedUser();
    $rows = fn (string $table) => DB::connection('mysql')->table($table)->value('name');

    expect($rows('companies'))->toBe('Northline Freight')
        ->and($rows('users'))->toBe('Maya Chen');
});

test('a verification email says how long its code still works', function (?int $minutes, ?string $words) {
    Carbon::setTestNow('2026-12-28 09:00:00');

    try {
        $mail = new VerificationMail(MailSamples::verificationCode('email_verification', ['expires_at' => $minutes === null ? null : now()->addMinutes($minutes)]));

        expect($mail->build()->viewData['expiresIn'])->toBe($words);
    } finally {
        Carbon::setTestNow();
    }
})->with([
    [60, '1 hour'],
    [120, '2 hours'],
    [10, '10 minutes'],
    [-5, '1 minute'],
    [null, null],
]);

test('emails of installed extensions nobody registered are listed without a preview', function () {
    $project = sys_get_temp_dir() . '/fleetbase-mail-previews-' . uniqid();
    $source  = $project . '/vendor/acme/parcel-api/src';
    mkdir($source . '/Mail', 0777, true);
    mkdir($project . '/vendor/composer', 0777, true);
    file_put_contents($project . '/composer.json', json_encode(['name' => 'fleetbase/extensions']));
    file_put_contents($project . '/vendor/composer/installed.json', json_encode(['packages' => [
        ['name' => 'acme/parcel-api', 'keywords' => ['fleetbase-extension'], 'autoload' => ['psr-4' => ['Acme\\Parcel\\' => 'src/']]],
        ['name' => 'acme/library', 'autoload' => ['psr-4' => ['Acme\\Library\\' => 'src/']]],
    ]]));
    file_put_contents($source . '/Mail/ParcelSent.php', '<?php namespace Acme\Parcel\Mail; class ParcelSent extends \Illuminate\Mail\Mailable {}');
    file_put_contents($source . '/Mail/ParcelLost.php', '<?php namespace Acme\Parcel\Mail; class ParcelLost extends \Illuminate\Mail\Mailable {}');
    file_put_contents($source . '/Mail/BaseMail.php', '<?php namespace Acme\Parcel\Mail; abstract class BaseMail extends \Illuminate\Mail\Mailable {}');
    file_put_contents($source . '/Mail/Broken.php', '<?php throw new RuntimeException("cannot load");');
    $autoload = function (string $class) use ($source) {
        if (str_starts_with($class, 'Acme\\Parcel\\')) {
            require $source . '/' . str_replace('\\', '/', substr($class, strlen('Acme\\Parcel\\'))) . '.php';
        }
    };
    spl_autoload_register($autoload);
    $listed = fn () => array_values(array_filter(MailPreviews::all(), fn (array $email) => str_starts_with($email['class'], 'Acme\\')));

    try {
        Utils::useExtensionsProjectPath($project);

        expect($listed())->toHaveCount(2)
            ->and($listed()[0])->toMatchArray(['name' => 'Parcel Lost', 'package' => 'Parcel', 'group' => 'Not previewable', 'previewable' => false]);

        // One registered email names the package the others are listed under
        MailPreviews::register('Acme Parcels', [['class' => 'Acme\\Parcel\\Mail\\ParcelSent', 'name' => 'Parcel sent', 'sample' => fn () => null]]);

        expect(array_column($listed(), 'package', 'name'))->toBe(['Parcel sent' => 'Acme Parcels', 'Parcel Lost' => 'Acme Parcels']);
    } finally {
        spl_autoload_unregister($autoload);
        Utils::useExtensionsProjectPath(null);
        Utils::deleteDirectory($project);
    }
});
