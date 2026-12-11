<?php

namespace App\Services\Ocpi;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Validator;

class RecordNormalizer
{
    public function normalize(
        string $module,
        array $record,
        bool $includeElectricalRatings = true,
        bool $includeEvseCapabilities = true,
    ): array {
        $common = ['country_code' => 'required|string|regex:/^[A-Z]{2}$/', 'party_id' => 'required|string|regex:/^[A-Z0-9]{3}$/', 'id' => 'required|string|max:64', 'last_updated' => 'required|date'];
        $rules = match ($module) {
            'locations' => ['publish' => 'required|boolean', 'name' => 'sometimes|string|max:255', 'address' => 'required|string|max:255', 'city' => 'required|string|max:255', 'country' => 'required|string|regex:/^[A-Z]{3}$/', 'coordinates' => 'required|array', 'coordinates.latitude' => 'required|numeric|between:-90,90', 'coordinates.longitude' => 'required|numeric|between:-180,180', 'evses' => 'sometimes|array|list|max:100', 'evses.*.uid' => 'required|string|max:64', 'evses.*.status' => 'required|in:AVAILABLE,BLOCKED,CHARGING,INOPERATIVE,OUTOFORDER,PLANNED,REMOVED,RESERVED,UNKNOWN', 'evses.*.connectors' => 'required|array|list|min:1|max:20', 'evses.*.connectors.*.id' => 'required|string|max:64', 'evses.*.connectors.*.standard' => 'required|string|max:64'],
            'tariffs' => ['currency' => 'required|string|regex:/^[A-Z]{3}$/', 'elements' => 'required|array|list|min:1|max:100', 'elements.*.price_components' => 'required|array|list|min:1|max:20', 'elements.*.price_components.*.type' => 'required|in:ENERGY,FLAT,PARKING_TIME,TIME', 'elements.*.price_components.*.price' => 'required|numeric|min:0|max:1000000', 'elements.*.price_components.*.step_size' => 'required|integer|min:1|max:1000000', 'elements.*.price_components.*.vat' => 'sometimes|numeric|between:0,100'],
            'sessions' => ['start_date_time' => 'required|date', 'end_date_time' => 'required_if:status,COMPLETED|nullable|date', 'kwh' => 'required|numeric|min:0|max:1000000', 'currency' => 'required|string|regex:/^[A-Z]{3}$/', 'status' => 'required|in:ACTIVE,COMPLETED,INVALID,PENDING,RESERVATION', 'location_id' => 'required|string|max:64', 'evse_uid' => 'required|string|max:64', 'connector_id' => 'required|string|max:64', 'total_cost' => 'sometimes|array', 'total_cost.excl_vat' => 'sometimes|numeric|min:0|max:1000000000', 'total_cost.incl_vat' => 'sometimes|numeric|min:0|max:1000000000'],
            'cdrs' => ['credit' => 'sometimes|boolean', 'credit_reference_id' => 'required_if:credit,true|prohibited_unless:credit,true|string|max:64', 'session_id' => 'sometimes|nullable|string|max:64', 'start_date_time' => 'required|date', 'end_date_time' => 'required|date', 'currency' => 'required|string|regex:/^[A-Z]{3}$/', 'total_energy' => 'required|numeric|min:0|max:1000000', 'total_time' => 'required|numeric|min:0|max:1000000', 'total_cost' => 'required|array', 'total_cost.excl_vat' => 'required|numeric|min:0|max:1000000000', 'total_cost.incl_vat' => 'sometimes|numeric|min:0|max:1000000000', 'cdr_location' => 'required|array', 'cdr_location.id' => 'required|string|max:64', 'cdr_location.evse_uid' => 'required|string|max:64', 'cdr_location.connector_id' => 'required|string|max:64'],
            default => throw new OcpiException('Unsupported OCPI record module.'),
        };
        // Laravel's boolean rule also admits numeric/string 0 and 1.
        // Publication is explicit peer JSON authority, not a coercible flag.
        if ($module === 'locations' && ! is_bool($record['publish'] ?? null)) {
            throw new OcpiException('Invalid locations record fields: publish');
        }
        $validator = Validator::make($record, $common + $rules);
        if ($validator->fails()) {
            throw new OcpiException('Invalid '.$module.' record fields: '.implode(', ', array_keys($validator->errors()->toArray())));
        }
        // OCPI 2.2.1 DateTime is UTC whether or not a trailing Z is present.
        // Numeric offsets, local-server dates and relative text are not peer UTC.
        $utcInstants = [];
        foreach (['last_updated', 'start_date_time', 'end_date_time'] as $field) {
            if (! array_key_exists($field, $record) || $record[$field] === null) {
                continue;
            }
            if (! is_string($record[$field])
                || ! preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d{1,6})?Z?$/D', $record[$field])
                || str_starts_with($record[$field], '0000-')) {
                throw new OcpiException('Invalid '.$module.' record fields: '.$field);
            }
            $format = '!Y-m-d\\TH:i:s'
                .(str_contains($record[$field], '.') ? '.u' : '')
                .(str_ends_with($record[$field], 'Z') ? '\\Z' : '');
            $instant = DateTimeImmutable::createFromFormat($format, $record[$field], new DateTimeZone('UTC'));
            if (! $instant || DateTimeImmutable::getLastErrors() !== false) {
                throw new OcpiException('Invalid '.$module.' record fields: '.$field);
            }
            $utcInstants[$field] = $instant;
        }
        // Laravel's generic after_or_equal uses the server timezone for a
        // Z-free date. Compare the parsed OCPI UTC instants instead.
        if (isset($utcInstants['start_date_time'], $utcInstants['end_date_time'])
            && $utcInstants['end_date_time'] < $utcInstants['start_date_time']) {
            throw new OcpiException('Invalid '.$module.' record fields: end_date_time');
        }
        if ($module === 'locations') {
            $uids = [];
            foreach ($record['evses'] ?? [] as $evse) {
                if (in_array($evse['uid'], $uids, true)) {
                    throw new OcpiException('Ambiguous location EVSE identity.');
                }
                $uids[] = $evse['uid'];
                $ids = [];
                foreach ($evse['connectors'] as $connector) {
                    if (in_array($connector['id'], $ids, true)) {
                        throw new OcpiException('Ambiguous EVSE connector identity.');
                    }
                    $ids[] = $connector['id'];
                }
            }
        }
        $updated = CarbonImmutable::parse($record['last_updated'], 'UTC')->utc();
        if ($updated->greaterThan(now()->addMinutes(5))) {
            throw new OcpiException('Operator record timestamp is in the future.');
        }
        $identity = ['country_code' => $record['country_code'], 'party_id' => $record['party_id'], 'id' => $record['id'], 'last_updated' => $updated->toISOString()];
        $n = match ($module) {
            'locations' => ['connector_standards' => $this->standards($record['evses'] ?? []), 'name' => $record['name'] ?? $record['id'], 'publish' => $record['publish'], 'address' => $record['address'], 'city' => $record['city'], 'country' => $record['country'], 'latitude' => (string) $record['coordinates']['latitude'], 'longitude' => (string) $record['coordinates']['longitude'], 'evses' => $this->evses($record['evses'] ?? [], $includeElectricalRatings, $includeEvseCapabilities), 'availability' => 'unknown', 'remote_control' => false, 'reservable' => false],
            'tariffs' => ['currency' => $record['currency'], 'elements' => array_map(fn ($e) => ['price_components' => array_map(fn ($c) => ['type' => $c['type'], 'price' => (string) $c['price'], 'step_size' => (int) $c['step_size'], 'vat' => isset($c['vat']) ? (string) $c['vat'] : null], $e['price_components'])], $record['elements']), 'billing_eligible' => false],
            'sessions' => ['currency' => $record['currency'], 'status' => $record['status'], 'start_date_time' => CarbonImmutable::parse($record['start_date_time'], 'UTC')->utc()->toISOString(), 'end_date_time' => isset($record['end_date_time']) ? CarbonImmutable::parse($record['end_date_time'], 'UTC')->utc()->toISOString() : null, 'energy_kwh' => (string) $record['kwh'], 'location_id' => $record['location_id'], 'evse_uid' => $record['evse_uid'], 'connector_id' => $record['connector_id'], 'cost' => $this->cost($record['total_cost'] ?? []), 'billing_eligible' => false],
            'cdrs' => ['credit' => (bool) ($record['credit'] ?? false), 'credit_reference_id' => $record['credit_reference_id'] ?? null, 'session_id' => $record['session_id'] ?? null, 'currency' => $record['currency'], 'start_date_time' => CarbonImmutable::parse($record['start_date_time'], 'UTC')->utc()->toISOString(), 'end_date_time' => CarbonImmutable::parse($record['end_date_time'], 'UTC')->utc()->toISOString(), 'energy_kwh' => (string) $record['total_energy'], 'time_hours' => (string) $record['total_time'], 'cost' => $this->cost($record['total_cost']), 'location_id' => $record['cdr_location']['id'], 'evse_uid' => $record['cdr_location']['evse_uid'], 'connector_id' => $record['cdr_location']['connector_id'], 'billing_eligible' => false],
        };

        if ($module === 'locations' && $includeElectricalRatings) {
            $n['connector_ratings_projection'] = 1;
        }
        if ($module === 'locations' && $includeEvseCapabilities) {
            $n['evse_capabilities_projection'] = 1;
        }

        return $identity + $n;
    }

    private function evses(array $evses, bool $includeElectricalRatings, bool $includeEvseCapabilities): array
    {
        return array_map(static fn (array $evse) => [
            'uid' => $evse['uid'],
            'reported_status' => $evse['status'],
            'connectors' => array_map(static fn (array $connector) => [
                'id' => $connector['id'],
                'standard' => $connector['standard'],
            ] + ($includeElectricalRatings ? ConnectorElectricalRatings::project($connector) : []), $evse['connectors']),
        ] + ($includeEvseCapabilities ? ['capabilities' => EvseCapabilityProjection::project($evse['capabilities'] ?? null)] : []), $evses);
    }

    private function standards(array $evses): array
    {
        $standards = [];
        foreach ($evses as $evse) {
            if ($evse['status'] === 'REMOVED') {
                continue;
            }
            foreach ($evse['connectors'] as $connector) {
                $standards[] = $connector['standard'];
            }
        }
        $standards = array_values(array_unique($standards));
        sort($standards, SORT_STRING);

        return $standards;
    }

    private function cost(array $cost): array
    {
        return array_filter(['excl_vat' => isset($cost['excl_vat']) ? (string) $cost['excl_vat'] : null, 'incl_vat' => isset($cost['incl_vat']) ? (string) $cost['incl_vat'] : null], fn ($v) => $v !== null);
    }

    public function hash(array $record, bool $preserveZeroFraction = true): string
    {
        $canonical = function ($value) use (&$canonical) {
            if (! is_array($value)) {
                return $value;
            }if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($canonical, $value);
        };

        return hash('sha256', json_encode($canonical($record), JSON_THROW_ON_ERROR | ($preserveZeroFraction ? JSON_PRESERVE_ZERO_FRACTION : 0)));
    }
}
