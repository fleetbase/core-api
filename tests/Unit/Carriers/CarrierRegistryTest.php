<?php

namespace Fleetbase\Carriers {
    // the host app's helpers; core-api's test harness has neither
    if (!function_exists('Fleetbase\\Carriers\\report')) {
        function report(\Throwable $failed): void
        {
            $GLOBALS['carrier_test_reported'][] = $failed;
        }
    }

    if (!function_exists('Fleetbase\\Carriers\\rescue')) {
        function rescue(callable $callback, mixed $rescue = null, bool|callable $report = true): mixed
        {
            try {
                return $callback();
            } catch (\Throwable $failed) {
                if (value($report, $failed)) {
                    report($failed);
                }

                return value($rescue, $failed);
            }
        }
    }
}

namespace {
    use Fleetbase\Carriers\Account;
    use Fleetbase\Carriers\Address;
    use Fleetbase\Carriers\BaseCarrier;
    use Fleetbase\Carriers\Booking;
    use Fleetbase\Carriers\CarrierException;
    use Fleetbase\Carriers\CarrierProfile;
    use Fleetbase\Carriers\Carriers;
    use Fleetbase\Carriers\Pickup;
    use Fleetbase\Carriers\Rate;
    use Fleetbase\Carriers\ShipmentRequest;
    use Fleetbase\Carriers\WebhookRequest;
    use Illuminate\Http\Client\Factory as HttpFactory;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Facade;

    class CarrierRegistryTestZebra extends BaseCarrier
    {
        public function profile(): CarrierProfile
        {
            return new CarrierProfile('zebra-post', 'zebra Post');
        }

        public function minorOf(float|int|string $amount, string $currency): int
        {
            return $this->minor($amount, $currency);
        }

        public function majorOf(int $amount, string $currency): float
        {
            return $this->major($amount, $currency);
        }

        public function client(Account $account): Illuminate\Http\Client\PendingRequest
        {
            return $this->http($account);
        }
    }

    class CarrierRegistryTestAcme extends BaseCarrier
    {
        public function profile(): CarrierProfile
        {
            return new CarrierProfile('acme', 'Acme');
        }
    }

    class CarrierRegistryTestBroken extends BaseCarrier
    {
        public function __construct()
        {
            throw new RuntimeException('The extension forgot its config.');
        }

        public function profile(): CarrierProfile
        {
            return new CarrierProfile('broken', 'Broken');
        }
    }

    function carrier_registry_reset(): void
    {
        Closure::bind(static function (): void {
            static::$drivers   = [];
            static::$listeners = [];
        }, null, Carriers::class)();
        $GLOBALS['carrier_test_reported'] = [];
    }

    beforeEach(function () {
        bind_test_container();
        carrier_registry_reset();
    });

    afterEach(function () {
        carrier_registry_reset();
        Facade::clearResolvedInstances();
    });

    test('carriers come back by key in the order of their names, and a key registered again is replaced', function () {
        $zebra = new CarrierRegistryTestZebra();
        $acme  = new CarrierRegistryTestAcme();
        $again = new CarrierRegistryTestAcme();

        expect(Carriers::any())->toBeFalse()
            ->and(Carriers::all())->toBe([]);

        Carriers::register($zebra);
        Carriers::register($acme);
        Carriers::register($again);

        expect(array_keys(Carriers::all()))->toBe(['acme', 'zebra-post'])
            ->and(Carriers::get('acme'))->toBe($again)
            ->and(Carriers::get('nope'))->toBeNull()
            ->and(Carriers::get(null))->toBeNull()
            ->and(Carriers::has('zebra-post'))->toBeTrue()
            ->and(Carriers::has('nope'))->toBeFalse()
            ->and(Carriers::any())->toBeTrue()
            ->and(array_map(fn (CarrierProfile $profile) => $profile->key, Carriers::profiles()))->toBe(['acme', 'zebra-post']);

        Carriers::forget('acme');
        expect(array_keys(Carriers::all()))->toBe(['zebra-post']);

        Carriers::forget();
        expect(Carriers::any())->toBeFalse();
    });

    test('a carrier registered by class is made when first needed, and a broken one is reported and left out', function () {
        Carriers::register(CarrierRegistryTestAcme::class);
        Carriers::register(CarrierRegistryTestBroken::class);

        $all = Carriers::all();

        expect(array_keys($all))->toBe(['acme'])
            ->and($all['acme'])->toBeInstanceOf(CarrierRegistryTestAcme::class)
            ->and($GLOBALS['carrier_test_reported'])->toHaveCount(1)
            ->and($GLOBALS['carrier_test_reported'][0]->getMessage())->toBe('The extension forgot its config.')
            // made once: asking again gives the same driver
            ->and(Carriers::get('acme'))->toBe($all['acme']);
    });

    test('a class that is not a carrier driver is refused', function () {
        expect(fn () => Carriers::register(stdClass::class))->toThrow(InvalidArgumentException::class, 'stdClass is not a carrier driver.');
    });

    test('a module listens for updates by its key, and listening again replaces its listener', function () {
        $first  = fn () => false;
        $second = fn () => true;

        Carriers::listen('pallet', $first);
        Carriers::listen('fleet-ops', $first);
        Carriers::listen('pallet', $second);

        expect(Carriers::listeners())->toBe(['pallet' => $second, 'fleet-ops' => $first]);
    });

    test('a base carrier refuses in words everything it was not taught', function () {
        $carrier = new CarrierRegistryTestZebra();
        $account = new Account('acct_1', 'zebra-post', 'company-1', 'Zebra');
        $address = new Address(country: 'NO');
        $request = new ShipmentRequest('ref-1', 'SO-1', $address, $address, [], 'NOK');
        $booking = new Booking('B-1');
        $rate    = new Rate('STD', 'Standard', 0, 'NOK');
        $pickup  = new Pickup('PU-1');
        $at      = Carbon::parse('2024-03-01 09:00:00');

        expect($carrier->test($account))->toBeNull()
            ->and($carrier->sharedCredentials('company-1'))->toBe([])
            ->and($carrier->find($account, 'ref-1'))->toBeNull()
            ->and($carrier->trackingUrl('TRK-1', $account))->toBeNull();

        // connected and disconnected do nothing, and say nothing
        $carrier->connected($account);
        $carrier->disconnected($account);

        $refusals = [
            'give rates'                    => fn () => $carrier->rates($account, $request),
            'take bookings from here'       => fn () => $carrier->book($account, $request, $rate),
            'cancel a collection from here' => fn () => $carrier->cancelPickup($account, $pickup, $booking),
            'cancel a booking from here'    => fn () => $carrier->cancel($account, $booking),
            'answer where a booking is'     => fn () => $carrier->track($account, $booking),
            'send updates'                  => fn () => $carrier->webhook($account, new WebhookRequest('POST', [], '')),
            'make return labels'            => fn () => $carrier->returnLabel($account, $request),
            'collect on request'            => fn () => $carrier->schedulePickup($account, $address, [$booking], $at, $at->copy()->addHour()),
            'check addresses'               => fn () => $carrier->validateAddress($account, $address),
        ];

        foreach ($refusals as $what => $call) {
            try {
                $call();
                $this->fail("Expected the carrier to refuse to {$what}.");
            } catch (CarrierException $refused) {
                expect($refused->kind)->toBe(CarrierException::UNSUPPORTED)
                    ->and($refused->getMessage())->toBe("This carrier does not {$what}.");
            }
        }
    });

    test('a base carrier converts money by the currency’s decimals', function () {
        $carrier = new CarrierRegistryTestZebra();

        expect(BaseCarrier::decimals('eur'))->toBe(2)
            ->and(BaseCarrier::decimals('JPY'))->toBe(0)
            ->and(BaseCarrier::decimals('kwd'))->toBe(3)
            ->and($carrier->minorOf('12.4', 'EUR'))->toBe(1240)
            ->and($carrier->minorOf(12.345, 'EUR'))->toBe(1235)
            ->and($carrier->minorOf(1500, 'JPY'))->toBe(1500)
            ->and($carrier->minorOf(1.2345, 'BHD'))->toBe(1235)
            ->and($carrier->majorOf(1240, 'EUR'))->toBe(12.4)
            ->and($carrier->majorOf(1500, 'JPY'))->toBe(1500.0)
            ->and($carrier->majorOf(1235, 'OMR'))->toBe(1.235);
    });

    test('a base carrier’s client gives up when the account’s time is over', function () {
        bind_test_container()->instance(HttpFactory::class, new HttpFactory());
        Facade::clearResolvedInstance(HttpFactory::class);
        $carrier = new CarrierRegistryTestZebra();

        $slow    = $carrier->client(new Account('acct_1', 'zebra-post', 'company-1', 'Zebra', timeout: 30))->getOptions();
        $quick   = $carrier->client(new Account('acct_2', 'zebra-post', 'company-1', 'Zebra', timeout: 3))->getOptions();

        expect($slow['timeout'])->toBe(30)
            ->and($slow['connect_timeout'])->toBe(5)
            ->and($slow['headers']['Accept'])->toBe('application/json')
            ->and($quick['timeout'])->toBe(3)
            ->and($quick['connect_timeout'])->toBe(3);
    });
}
