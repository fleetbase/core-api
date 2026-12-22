<?php

use Fleetbase\Carriers\Account;
use Fleetbase\Carriers\Address;
use Fleetbase\Carriers\AddressCheck;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\Capability;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Field;
use Fleetbase\Carriers\Label;
use Fleetbase\Carriers\Parcel;
use Fleetbase\Carriers\ParcelItem;
use Fleetbase\Carriers\Pickup;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\SharedCredentials;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingEvent;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\Carriers\WebhookRequest;
use Fleetbase\Carriers\WebhookResult;
use Illuminate\Support\Carbon;

test('an account falls back to the default for a credential or option that is missing or empty', function () {
    $account = new Account('acct_1', 'acme-post', 'company-1', 'Acme', ['key' => 'abc', 'empty' => '', 'zero' => 0], true, ['label_format' => 'zpl', 'label_size' => null], 'https://hooks.test/1', 30);

    expect($account->credential('key'))->toBe('abc')
        ->and($account->credential('empty', 'fallback'))->toBe('fallback')
        ->and($account->credential('missing', 'fallback'))->toBe('fallback')
        ->and($account->credential('zero', 'fallback'))->toBe(0)
        ->and($account->option('label_format'))->toBe('zpl')
        ->and($account->option('label_size', '4x6'))->toBe('4x6')
        ->and($account->option('default_service'))->toBeNull()
        ->and($account->isSandbox)->toBeTrue()
        ->and($account->webhookUrl)->toBe('https://hooks.test/1')
        ->and($account->timeout)->toBe(30);

    $defaults = new Account('acct_2', 'acme-post', 'company-1', 'Acme');
    expect($defaults->credentials)->toBe([])
        ->and($defaults->isSandbox)->toBeFalse()
        ->and($defaults->webhookUrl)->toBeNull()
        ->and($defaults->timeout)->toBe(15);
});

test('an address knows whether it is on the map and writes itself on one line', function () {
    $address = new Address('Ann', 'Acme', '1 Main St', null, 'Oslo', null, '0150', 'NO', lat: 59.9, lng: 10.7);

    expect($address->hasPoint())->toBeTrue()
        ->and($address->line())->toBe('1 Main St, Oslo, 0150, NO')
        ->and((new Address(lat: 0.0, lng: 0.0))->hasPoint())->toBeFalse()
        ->and((new Address(lat: 0.0, lng: 0.5))->hasPoint())->toBeTrue()
        ->and((new Address(lat: 1.0))->hasPoint())->toBeFalse()
        ->and((new Address())->line())->toBe('');

    expect($address->toArray())->toMatchArray(['name' => 'Ann', 'company' => 'Acme', 'line1' => '1 Main St', 'line2' => null, 'country' => 'NO', 'lat' => 59.9, 'lng' => 10.7, 'timezone' => null]);
});

test('an address is read from an array: text trimmed, blanks as null, the country upper case, points as floats', function () {
    $address = Address::fromArray(['name' => '  Ann ', 'company' => '   ', 'line1' => '1 Main St', 'city' => 'Oslo', 'country' => ' no ', 'lat' => '59.91', 'lng' => 'east', 'timezone' => 'Europe/Oslo', 'email' => 'ann@example.test']);

    expect($address->name)->toBe('Ann')
        ->and($address->company)->toBeNull()
        ->and($address->line2)->toBeNull()
        ->and($address->country)->toBe('NO')
        ->and($address->lat)->toBe(59.91)
        ->and($address->lng)->toBeNull()
        ->and($address->timezone)->toBe('Europe/Oslo')
        ->and($address->email)->toBe('ann@example.test')
        ->and(Address::fromArray([])->country)->toBeNull();

    expect(Address::fromArray($address->toArray()))->toEqual($address);
});

test('an address check keeps what the carrier thought', function () {
    $suggestion = new Address(line1: '1 Main Street');
    $check      = new AddressCheck(false, ['The street was spelled out.'], $suggestion);

    expect($check->isValid)->toBeFalse()
        ->and($check->messages)->toBe(['The street was spelled out.'])
        ->and($check->suggestion)->toBe($suggestion)
        ->and((new AddressCheck(true))->messages)->toBe([])
        ->and((new AddressCheck(true))->suggestion)->toBeNull();
});

test('a booking lists every tracking number once: its own, its parcels’, its labels’', function () {
    $booking = new Booking(
        'ref-1',
        'TRK-0',
        labels: [new Label(content: '%PDF', parcel: 'CTN-1', trackingNumber: 'TRK-1'), new Label(url: 'https://labels.test/2', trackingNumber: 'TRK-2'), new Label(url: 'https://labels.test/3')],
        parcels: ['CTN-1' => 'TRK-1', 'CTN-3' => 'TRK-3'],
    );

    expect($booking->trackingNumbers())->toBe(['TRK-0', 'TRK-1', 'TRK-3', 'TRK-2'])
        ->and($booking->status)->toBe(TrackingStatus::PENDING)
        ->and((new Booking('ref-2'))->trackingNumbers())->toBe([]);
});

test('a label needs its content or the address it is kept at', function () {
    $label = new Label(Label::ZPL, '^XA^XZ', kind: Label::CUSTOMS);

    expect($label->format)->toBe('zpl')
        ->and($label->content)->toBe('^XA^XZ')
        ->and($label->kind)->toBe(Label::CUSTOMS)
        ->and(Label::KINDS)->toContain(Label::PROOF, Label::WAYBILL);

    expect(fn () => new Label())->toThrow(InvalidArgumentException::class, 'A label has its content or an address it is kept at.');
});

test('a parcel has a volume only with all three sizes', function () {
    $item   = new ParcelItem('T-shirt', 2, 'TS-1', 1500, 0.2, '6109', 'PT', 'Cotton T-shirt');
    $parcel = new Parcel('CTN-1', 2.5, 50, 40, 30, 3000, 'Clothes', [$item]);

    expect($parcel->hasDimensions())->toBeTrue()
        ->and($parcel->volume())->toBe(0.06)
        ->and($parcel->items[0]->quantity)->toBe(2)
        ->and($parcel->items[0]->hsCode)->toBe('6109')
        ->and((new Parcel('CTN-2', 1.0, 50, 0, 30))->hasDimensions())->toBeFalse()
        ->and((new Parcel('CTN-2', 1.0, 50, null, 30))->volume())->toBeNull();
});

test('a pickup and shared credentials keep what they were given', function () {
    $from   = Carbon::parse('2024-03-01 09:00:00');
    $pickup = new Pickup('PU-1', $from, $from->copy()->addHours(4), 'Back door');
    $shared = new SharedCredentials('cred_1', 'Pallet · Main', ['key' => 'k'], true);

    expect($pickup->reference)->toBe('PU-1')
        ->and($pickup->until->format('H:i'))->toBe('13:00')
        ->and($pickup->note)->toBe('Back door')
        ->and((new Pickup('PU-2'))->from)->toBeNull()
        ->and($shared->credentials)->toBe(['key' => 'k'])
        ->and($shared->isSandbox)->toBeTrue()
        ->and((new SharedCredentials('cred_2', 'Other', []))->isSandbox)->toBeFalse();
});

test('a rate goes to an array and back', function () {
    $rate = new Rate('EXP', 'Express', 1240, 'eur', 'q-1', Carbon::parse('2024-03-02T12:00:00+01:00'), 1, false, Carbon::parse('2024-03-01T18:00:00+00:00'), 'By noon', ['quote' => 7]);

    $array = $rate->toArray();
    expect($array)->toBe([
        'service'      => 'EXP',
        'service_name' => 'Express',
        'amount'       => 1240,
        'currency'     => 'EUR',
        'id'           => 'q-1',
        'arrives_at'   => '2024-03-02T12:00:00+01:00',
        'transit_days' => 1,
        'is_tracked'   => false,
        'expires_at'   => '2024-03-01T18:00:00+00:00',
        'note'         => 'By noon',
        'meta'         => ['quote' => 7],
    ]);

    $back = Rate::fromArray($array);
    expect($back->toArray())->toBe($array);

    $bare = Rate::fromArray(['service' => 'STD', 'amount' => '500', 'currency' => 'NOK']);
    expect($bare->serviceName)->toBe('STD')
        ->and($bare->amount)->toBe(500)
        ->and($bare->arrivesAt)->toBeNull()
        ->and($bare->transitDays)->toBeNull()
        ->and($bare->isTracked)->toBeTrue()
        ->and($bare->meta)->toBe([]);
});

test('a shipment request knows its drop-offs, whether it crosses a border, its weight and its value', function () {
    $from     = new Address(country: 'no');
    $to       = new Address(city: 'Stockholm', country: 'SE');
    $stop     = new Address(city: 'Gothenburg', country: 'SE');
    $parcels  = [new Parcel('CTN-1', 1.2345, value: 1000), new Parcel('CTN-2', 0.5, value: 250)];
    $request  = new ShipmentRequest('ref-1', 'SO-1', $from, $to, $parcels, 'NOK', stops: ['a' => $stop, 'b' => $to]);

    expect($request->dropoffs())->toBe([$stop, $to])
        ->and($request->isInternational())->toBeTrue()
        ->and($request->weight())->toBe(1.735)
        ->and($request->value())->toBe(1250);

    $domestic = new ShipmentRequest('ref-2', 'SO-2', new Address(country: 'se'), $to, [new Parcel('CTN-1'), new Parcel('CTN-2', 1.0)], 'SEK');
    expect($domestic->dropoffs())->toBe([$to])
        ->and($domestic->isInternational())->toBeFalse()
        ->and($domestic->weight())->toBeNull()
        ->and($domestic->value())->toBe(0);

    $unknown = new ShipmentRequest('ref-3', 'SO-3', new Address(), $to, [], 'SEK');
    expect($unknown->isInternational())->toBeFalse();
});

test('tracking, its events and its statuses refuse a status Fleetbase does not know', function () {
    $at    = Carbon::parse('2024-03-01T10:00:00+01:00');
    $event = new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Arrived at sort facility', $at, 'AF', 'Leipzig, DE', 'TRK-1', 'ev-1');
    $track = new Tracking(TrackingStatus::DELIVERED, [$event], reference: 'ref-1', position: ['lat' => 1.0, 'lng' => 2.0]);

    expect($track->events[0]->location)->toBe('Leipzig, DE')
        ->and($track->reference)->toBe('ref-1')
        ->and($track->position)->toBe(['lat' => 1.0, 'lng' => 2.0])
        ->and(TrackingStatus::isFinal(TrackingStatus::DELIVERED))->toBeTrue()
        ->and(TrackingStatus::isFinal(TrackingStatus::IN_TRANSIT))->toBeFalse()
        ->and(TrackingStatus::isFinal(null))->toBeFalse()
        ->and(TrackingStatus::isKnown('exception'))->toBeTrue()
        ->and(TrackingStatus::isKnown('lost'))->toBeFalse();

    expect(fn () => new Tracking('lost'))->toThrow(InvalidArgumentException::class, '"lost" is not a tracking status.');
    expect(fn () => new TrackingEvent('lost', 'Gone', $at))->toThrow(InvalidArgumentException::class, '"lost" is not a tracking status.');
});

test('a webhook request reads headers by any case and its body as JSON', function () {
    $request = new WebhookRequest('POST', ['x-signature' => 'abc'], '{"event":{"type":"delivered"}}', ['ping' => '1'], '10.0.0.1');

    expect($request->header('X-Signature'))->toBe('abc')
        ->and($request->header('X-Missing', 'none'))->toBe('none')
        ->and($request->json())->toBe(['event' => ['type' => 'delivered']])
        ->and($request->json('event.type'))->toBe('delivered')
        ->and($request->json('event.missing', 'x'))->toBe('x')
        ->and($request->query)->toBe(['ping' => '1'])
        ->and($request->ip)->toBe('10.0.0.1')
        ->and((new WebhookRequest('GET', [], 'not json'))->json())->toBe([])
        ->and((new WebhookRequest('GET', [], '"a string"'))->json('a', 'd'))->toBe('d');
});

test('a webhook result carries updates or an answer', function () {
    $update = new Tracking(TrackingStatus::IN_TRANSIT, trackingNumber: 'TRK-1');

    $updates = WebhookResult::updates([$update]);
    expect($updates->updates)->toBe([$update])
        ->and($updates->status)->toBe(200)
        ->and($updates->body)->toBeNull();

    $answer = WebhookResult::answer(['challenge' => 'xyz'], 202);
    expect($answer->updates)->toBe([])
        ->and($answer->status)->toBe(202)
        ->and($answer->body)->toBe(['challenge' => 'xyz'])
        ->and(WebhookResult::answer()->body)->toBeNull();
});

test('a carrier exception says what kind of no it is, and only unavailable is worth trying again', function () {
    $previous = new RuntimeException('socket');

    $refused = CarrierException::refused('No service there.', ['code' => 7]);
    expect($refused->kind)->toBe(CarrierException::REFUSED)
        ->and($refused->context)->toBe(['code' => 7])
        ->and($refused->getMessage())->toBe('No service there.')
        ->and($refused->isRetriable())->toBeFalse();

    expect(CarrierException::credentials()->getMessage())->toBe('The carrier did not accept these keys.')
        ->and(CarrierException::credentials()->kind)->toBe(CarrierException::CREDENTIALS);

    $down = CarrierException::unavailable(previous: $previous);
    expect($down->kind)->toBe(CarrierException::UNAVAILABLE)
        ->and($down->getPrevious())->toBe($previous)
        ->and($down->isRetriable())->toBeTrue()
        ->and($down->getMessage())->toBe('The carrier did not answer. Try again in a moment.');

    expect(CarrierException::unsupported('give rates')->getMessage())->toBe('This carrier does not give rates.')
        ->and(CarrierException::unsupported('x')->kind)->toBe(CarrierException::UNSUPPORTED)
        ->and(CarrierException::signature()->kind)->toBe(CarrierException::SIGNATURE)
        ->and(CarrierException::signature()->getMessage())->toBe('The signature does not match.')
        ->and(CarrierException::notice('Connected, but…')->kind)->toBe(CarrierException::NOTICE)
        ->and((new CarrierException('plain'))->kind)->toBe(CarrierException::REFUSED);
});

test('a field is built fluently and shown without anything to hide', function () {
    $text = Field::text('account_number', 'Account number')->required()->help('Nine digits.')->placeholder('123456789')->default('000');

    expect($text->type)->toBe(Field::TEXT)
        ->and($text->isSecret())->toBeFalse()
        ->and($text->toArray())->toBe(['key' => 'account_number', 'label' => 'Account number', 'type' => 'text', 'required' => true, 'help' => 'Nine digits.', 'placeholder' => '123456789', 'default' => '000', 'options' => []]);

    $select = Field::select('region', 'Region', ['eu' => 'Europe', 1 => 'One']);
    expect($select->toArray()['options'])->toBe([['value' => 'eu', 'label' => 'Europe'], ['value' => '1', 'label' => 'One']])
        ->and($select->isRequired)->toBeFalse();

    expect(Field::secret('api_secret', 'Secret')->isSecret())->toBeTrue()
        ->and(Field::toggle('insure', 'Insure')->type)->toBe(Field::TOGGLE)
        ->and(Field::number('limit', 'Limit')->type)->toBe(Field::NUMBER)
        ->and(Field::text('a', 'A')->required()->required(false)->isRequired)->toBeFalse();
});

test('a carrier profile refuses a bad key or kind', function () {
    expect(fn () => new CarrierProfile('Acme Post', 'Acme'))->toThrow(InvalidArgumentException::class, 'A carrier\'s key is lower case letters, digits and dashes: "Acme Post" is not.');
    expect(fn () => new CarrierProfile('acme', 'Acme', 'truck'))->toThrow(InvalidArgumentException::class, 'A carrier is a parcel carrier or a courier: "truck" is neither.');
});

test('a carrier profile answers what it can do, where, and with which sizes and services', function () {
    $profile = new CarrierProfile(
        'acme-post',
        'Acme Post',
        CarrierProfile::COURIER,
        [Capability::BOOK, Capability::RATES],
        [Field::text('account', 'Account'), Field::secret('secret', 'Secret')],
        [['code' => 'EXP', 'name' => 'Express']],
        ['no', 'SE'],
        ['from.postcode'],
        ['pdf', 'zpl'],
        ['4x6', ['code' => 'A6', 'name' => '105 × 148 mm'], ['code' => 'BARE'], ['name' => 'no code']],
        true,
        'https://logo.test/acme.png',
        'Parcels across Scandinavia.',
        'Keys are under Settings.',
        'https://acme.test/keys',
        20,
    );

    expect($profile->can(Capability::RATES))->toBeTrue()
        ->and($profile->can(Capability::TRACK))->toBeFalse()
        ->and($profile->isCourier())->toBeTrue()
        ->and((new CarrierProfile('acme', 'Acme'))->isCourier())->toBeFalse()
        ->and($profile->serves('se'))->toBeTrue()
        ->and($profile->serves('NO'))->toBeTrue()
        ->and($profile->serves('DK'))->toBeFalse()
        ->and($profile->serves(null))->toBeTrue()
        ->and((new CarrierProfile('acme', 'Acme'))->serves('DK'))->toBeTrue()
        ->and($profile->field('secret')?->isSecret())->toBeTrue()
        ->and($profile->field('missing'))->toBeNull()
        ->and($profile->sizes())->toBe([['code' => '4x6', 'name' => '4x6'], ['code' => 'A6', 'name' => '105 × 148 mm'], ['code' => 'BARE', 'name' => 'BARE']])
        ->and($profile->sizeCodes())->toBe(['4x6', 'A6', 'BARE'])
        ->and($profile->serviceName('EXP'))->toBe('Express')
        ->and($profile->serviceName('NOPE'))->toBeNull()
        ->and($profile->serviceName(null))->toBeNull();

    $array = $profile->toArray();
    expect($array)->toMatchArray([
        'key'           => 'acme-post',
        'name'          => 'Acme Post',
        'kind'          => 'courier',
        'logo'          => 'https://logo.test/acme.png',
        'description'   => 'Parcels across Scandinavia.',
        'help'          => 'Keys are under Settings.',
        'help_url'      => 'https://acme.test/keys',
        'countries'     => ['no', 'SE'],
        'capabilities'  => ['book', 'rates'],
        'requires'      => ['from.postcode'],
        'services'      => [['code' => 'EXP', 'name' => 'Express']],
        'label_formats' => ['pdf', 'zpl'],
        'has_sandbox'   => true,
    ])->and($array['fields'][1]['type'])->toBe('secret')
        ->and($array['label_sizes'])->toHaveCount(3)
        ->and($profile->timeout)->toBe(20);
});
