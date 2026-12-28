<?php

namespace Fleetbase\Support;

use Fleetbase\Models\Company;
use Illuminate\Contracts\Mail\Mailable as MailableContract;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every email the installed packages can send, and what each looks like (System admin ›
 * Messaging › Previews).
 *
 * A package registers its emails from its service provider, each with when it is sent, who
 * gets it, and a closure that builds one from sample data:
 *
 *     MailPreviews::register('Fleet-Ops', [
 *         [
 *             'class'  => WorkOrderDispatched::class,
 *             'name'   => 'Work order dispatched',
 *             'group'  => 'Maintenance',
 *             'sent'   => 'When a work order is dispatched',
 *             'to'     => 'The assignee',
 *             'sample' => fn () => new WorkOrderDispatched($workOrder),
 *         ],
 *     ]);
 *
 * `sample` returns a mailable, a notification with a `toMail()`, or `[notification, notifiable]`.
 * It runs only when that preview is opened. The same class may be registered more than once
 * under different names, one for each form the email takes.
 *
 * An email class found in an installed package but registered by nobody is still listed, without
 * a preview, so the list never hides an email that can be sent.
 */
class MailPreviews
{
    /**
     * @var array<string, array<string, mixed>>
     */
    protected static array $registered = [];

    /**
     * @param array<int, array{class: class-string, name: string, sample: callable, group?: string, sent?: string, to?: string}> $emails
     */
    public static function register(string $package, array $emails): void
    {
        foreach ($emails as $email) {
            $id                      = Str::slug($package . ' ' . $email['name']);
            static::$registered[$id] = array_merge(
                ['group' => 'General', 'sent' => null, 'to' => null],
                $email,
                ['id' => $id, 'package' => $package]
            );
        }
    }

    /**
     * Drop every registration (tests).
     */
    public static function flush(): void
    {
        static::$registered = [];
    }

    /**
     * Every email, registered ones first, in the order their packages registered them.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        $emails = array_map([static::class, 'describe'], array_values(static::$registered));
        $known  = array_column(static::$registered, 'class');

        foreach (static::discover() as $class => $package) {
            if (in_array($class, $known, true)) {
                continue;
            }

            $emails[] = static::describe([
                'id'      => Str::slug($package . ' ' . Str::headline(class_basename($class))),
                'class'   => $class,
                'name'    => Str::headline(class_basename($class)),
                'package' => static::packageLabel($class) ?? $package,
                'group'   => 'Not previewable',
                'sent'    => null,
                'to'      => null,
            ]);
        }

        return $emails;
    }

    public static function has(string $id): bool
    {
        return isset(static::$registered[$id]);
    }

    /**
     * Render one email from its sample data, exactly as it would be sent. Nothing is sent, and
     * anything the email writes while it is built is rolled back.
     *
     * @return array<string, mixed>
     */
    public static function render(string $id): array
    {
        $email      = static::$registered[$id];
        $connection = DB::connection((new Company())->getConnectionName());
        $connection->beginTransaction();

        try {
            $sample                 = $email['sample']();
            [$message, $notifiable] = is_array($sample) ? $sample : [$sample, null];
            $mail                   = $message instanceof Notification ? $message->toMail($notifiable ?? MailSamples::user()) : $message;
            $html                   = (string) $mail->render();
        } finally {
            $connection->rollBack();
        }

        return static::describe($email) + [
            'subject' => $mail->subject ?: Str::headline(class_basename($message)),
            'from'    => static::sender($mail),
            'html'    => $html,
        ];
    }

    /**
     * The mailables and mail notifications of core and every installed extension.
     *
     * @return array<class-string, string> the class and the package it comes from
     */
    public static function discover(): array
    {
        $found = [];

        foreach (static::emailFolders() as [$package, $namespace, $folder]) {
            foreach (glob($folder . '/*.php') ?: [] as $file) {
                $class = $namespace . basename($file, '.php');

                if (static::isEmail($class)) {
                    $found[$class] = $package;
                }
            }
        }

        return $found;
    }

    /**
     * The `Mail` and `Notifications` folder of each installed Fleetbase package.
     *
     * @return array<int, array{0: string, 1: string, 2: string}> package label, namespace, path
     */
    protected static function emailFolders(): array
    {
        $folders = [];

        foreach (Utils::installedComposerPackages() as $package) {
            $isCore = $package['name'] === 'fleetbase/core-api';
            if (!$isCore && !in_array('fleetbase-extension', $package['keywords'] ?? [], true)) {
                continue;
            }

            $label = $isCore ? 'Core' : Str::headline(Str::beforeLast(Str::after($package['name'], '/'), '-api'));
            foreach ($package['autoload']['psr-4'] ?? [] as $namespace => $paths) {
                foreach ((array) $paths as $path) {
                    foreach (['Mail', 'Notifications'] as $kind) {
                        $folders[] = [$label, $namespace . $kind . '\\', Utils::composerPackagePath($package['name'], rtrim($path, '/') . '/' . $kind)];
                    }
                }
            }
        }

        return $folders;
    }

    protected static function isEmail(string $class): bool
    {
        try {
            if (!class_exists($class) || (new \ReflectionClass($class))->isAbstract()) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        return is_subclass_of($class, Mailable::class) || (is_subclass_of($class, Notification::class) && method_exists($class, 'toMail'));
    }

    /**
     * The name a package registered its other emails under, so an unregistered one sits with them.
     */
    protected static function packageLabel(string $class): ?string
    {
        // Fleetbase\FleetOps\Mail\WorkOrderDispatched is in Fleetbase\FleetOps
        $root = fn (string $name) => implode('\\', array_slice(explode('\\', $name), 0, -2));

        foreach (static::$registered as $email) {
            if ($root($email['class']) === $root($class)) {
                return $email['package'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $email
     *
     * @return array<string, mixed>
     */
    protected static function describe(array $email): array
    {
        return [
            'id'          => $email['id'],
            'name'        => $email['name'],
            'package'     => $email['package'],
            'group'       => $email['group'],
            'sent'        => $email['sent'],
            'to'          => $email['to'],
            'class'       => $email['class'],
            'previewable' => isset($email['sample']),
        ];
    }

    /**
     * Who the email is from: the address it sets itself, else the one under Messaging › Email.
     *
     * @param MailableContract|\Illuminate\Notifications\Messages\MailMessage $mail
     */
    protected static function sender($mail): string
    {
        // A mailable keeps a list of { address, name }; a mail message one [address, name].
        $from    = $mail->from ?? [];
        $address = data_get($from, '0.address') ?? (is_string($from[0] ?? null) ? $from[0] : null) ?? config('mail.from.address');
        $name    = data_get($from, '0.name') ?? (is_string($from[1] ?? null) ? $from[1] : null) ?? config('mail.from.name');

        return $name ? "{$name} <{$address}>" : (string) $address;
    }
}
