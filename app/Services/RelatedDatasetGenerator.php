<?php

namespace App\Services;

use App\Services\Support\DealershipPeriod;
use App\Services\Support\DeterministicRandom;
use DateTimeImmutable;
use DateTimeZone;

class RelatedDatasetGenerator
{
    private const VEHICLE_COLUMNS = [
        'voertuig_id' => 'car_reference', 'merk' => 'car_make', 'model' => 'car_model',
        'bouwjaar' => 'car_year', 'brandstof' => 'car_fuel', 'kleur' => 'car_color',
        'kilometerstand' => 'car_mileage',
    ];

    public function __construct(
        private readonly DatasetGenerator $datasets,
        private readonly CustomerGenerator $customers,
        private readonly DealershipDatasetGenerator $dealership,
    ) {}

    public function generate(string $scenario, int $count, int $seed, array $omitted, bool $includeRepeated = true, ?DealershipPeriod $period = null): array
    {
        $tables = match ($scenario) {
            'autobedrijf' => $this->dealership->generate($count, $seed, $this->vehicles($count + (int) ceil($count / 3), $seed, $period ? min(2025, (int) $period->start->format('Y')) : 2025), $period),
            'registraties' => $this->registrations($count, $seed),
            'verhuur' => $this->rentals($count, $seed),
        };
        $result = [];

        foreach (config('related_datasets')[$scenario]['tables'] as $name => $table) {
            $optional = array_diff_key($table['columns'], array_flip($table['required']));
            $excluded = $omitted[$name] ?? [];
            if (! $includeRepeated) {
                $excluded = array_merge($excluded, $table['repeated']);
            }
            $fields = array_diff_key($table['columns'], array_intersect_key($optional, array_flip($excluded)));
            $recordTemplate = array_fill_keys(array_keys($fields), null);
            $result[$name] = [
                'title' => $table['title'],
                'columns' => $this->columns($fields),
                'records' => array_map(static fn (array $row): array => array_replace($recordTemplate, array_intersect_key($row, $fields)), $tables[$name]),
            ];
        }

        return $result;
    }

    private function registrations(int $count, int $seed): array
    {
        $sources = [
            ['bron_id' => 'BRON-01', 'systeemnaam' => 'DealerCRM', 'omschrijving' => 'Klant- en aflevergegevens van een dealer'],
            ['bron_id' => 'BRON-02', 'systeemnaam' => 'Leasebeheer', 'omschrijving' => 'Klant- en voertuiggegevens van een leasemaatschappij'],
            ['bron_id' => 'BRON-03', 'systeemnaam' => 'Wagenparkbeheer', 'omschrijving' => 'Contact- en registratiegegevens van een wagenpark'],
        ];
        $customerFields = [
            'klantnummer' => 'customer_number', 'naam' => 'full_name', 'geboortedatum' => 'date_of_birth',
            'email' => 'email', 'telefoon' => 'phone', 'adres' => 'address', 'postcode' => 'postal_code', 'plaats' => 'city',
        ];
        $columns = $this->columns(self::VEHICLE_COLUMNS + $customerFields + ['op_naam_sinds' => 'car_registered_on']);
        $profiles = $this->datasets->generate($columns, $count, $seed, 'customer_profiles');
        $customers = $vehicles = $registrations = [];
        $sourceByCustomer = [];

        foreach ($profiles as $index => $profile) {
            $customerId = $profile['klantnummer'];
            if (! isset($customers[$customerId])) {
                $sourceByCustomer[$customerId] = $sources[($seed + count($customers)) % count($sources)]['bron_id'];
                $customers[$customerId] = array_intersect_key($profile, $customerFields);
            }
            $plate = $this->plate('K', $seed, $index);
            $vehicles[] = ['kenteken' => $plate, 'bron_id' => $sourceByCustomer[$customerId]] + array_intersect_key($profile, self::VEHICLE_COLUMNS);
            $registrations[] = [
                'registratie_id' => sprintf('REG-%04d', $index + 1), 'klantnummer' => $customerId,
                'voertuig_id' => $profile['voertuig_id'], 'kenteken' => $plate, 'op_naam_sinds' => $profile['op_naam_sinds'],
                'klantnaam' => $profile['naam'], 'merk' => $profile['merk'], 'model' => $profile['model'],
            ];
        }

        return ['bronsystemen' => $sources, 'voertuigen' => $vehicles, 'klanten' => array_values($customers), 'registraties' => $registrations];
    }

    private function rentals(int $count, int $seed): array
    {
        $vehicleCount = (int) ceil($count / 3);
        $companyCount = (int) ceil($count / 4);
        $vehicles = $this->vehicles($vehicleCount, $seed);
        foreach ($vehicles as $index => &$vehicle) {
            $vehicle['kenteken'] = $this->plate('H', $seed, $index);
        }
        unset($vehicle);

        $companies = [];
        foreach ($this->customers->generate($companyCount, 'business', $seed) as $company) {
            $companies[] = [
                'bedrijf_id' => $company['customer_number'], 'bedrijfsnaam' => $company['company_name'],
                'rechtsvorm' => $company['legal_form'], 'contactpersoon' => $company['contact_full_name'],
                'email' => $company['email'], 'telefoon' => $company['phone'], 'postcode' => $company['postal_code'],
                'adres' => $company['street'].' '.$company['house_number'].($company['house_number_addition'] ?? ''), 'plaats' => $company['city'],
            ];
        }

        $branches = [
            ['vestiging_id' => 'VES-01', 'vestigingsnaam' => 'Verhuur Utrecht Centrum', 'plaats' => 'Utrecht'],
            ['vestiging_id' => 'VES-02', 'vestigingsnaam' => 'Verhuur Rotterdam Haven', 'plaats' => 'Rotterdam'],
            ['vestiging_id' => 'VES-03', 'vestigingsnaam' => 'Verhuur Eindhoven West', 'plaats' => 'Eindhoven'],
        ];
        $reference = new DateTimeImmutable(config('related_datasets.verhuur.reference_time'), new DateTimeZone('UTC'));
        $random = new DeterministicRandom($seed);
        $statuses = ['Afgerond', 'Lopend', 'Gereserveerd'];
        $locations = $rentals = [];
        $branchNames = array_column($branches, 'vestigingsnaam', 'vestiging_id');

        for ($index = 0; $index < $count; $index++) {
            $vehicleIndex = $index % $vehicleCount;
            $vehicle = $vehicles[$vehicleIndex];
            $lastRental = $index + $vehicleCount >= $count;
            $cycle = intdiv($index, $vehicleCount);
            $status = $lastRental ? $statuses[($seed + $vehicleIndex) % count($statuses)] : 'Afgerond';
            $startDays = match ($status) {
                'Gereserveerd' => $random->integer(1, 21),
                'Lopend' => -$random->integer(1, 3),
                'Afgerond' => -$random->integer(9, 21) - ($lastRental ? 0 : (3 - $cycle) * 28),
            };
            $start = $reference->modify(sprintf('%+d days', $startDays))->modify(sprintf('%+d hours', $random->integer(-4, 5)));
            $end = $start->modify('+'.$random->integer($status === 'Lopend' ? 5 : 1, 7).' days');
            $actualEnd = $status === 'Afgerond' ? $end->modify(sprintf('%+d hours', $random->integer(-3, 3))) : null;
            $pickup = $locations[$vehicleIndex] ?? $random->pick($branches)['vestiging_id'];
            $return = $random->pick($branches)['vestiging_id'];
            $locations[$vehicleIndex] = $return;
            $company = $companies[$index % $companyCount];

            $rentals[] = [
                'huur_id' => sprintf('HUUR-%04d', $index + 1),
                'bedrijf_id' => $company['bedrijf_id'], 'bedrijfsnaam' => $company['bedrijfsnaam'], 'contactpersoon' => $company['contactpersoon'],
                'voertuig_id' => $vehicle['voertuig_id'], 'kenteken' => $vehicle['kenteken'],
                'merk' => $vehicle['merk'], 'model' => $vehicle['model'],
                'ophaal_vestiging_id' => $pickup, 'inlever_vestiging_id' => $return,
                'ophaal_vestigingsnaam' => $branchNames[$pickup], 'inlever_vestigingsnaam' => $branchNames[$return],
                'huurstatus' => $status, 'starttijd' => $start->format('Y-m-d H:i:s'),
                'geplande_eindtijd' => $end->format('Y-m-d H:i:s'), 'werkelijke_eindtijd' => $actualEnd?->format('Y-m-d H:i:s'),
            ];
        }

        return ['voertuigen' => $vehicles, 'bedrijven' => $companies, 'vestigingen' => $branches, 'verhuur' => $rentals];
    }

    private function columns(array $types): array
    {
        return array_map(static fn (string $name, string $type): array => ['name' => $name, 'type' => $type], array_keys($types), array_values($types));
    }

    private function vehicles(int $count, int $seed, int $vehicleYear = 2025): array
    {
        return $this->datasets->generate($this->columns(self::VEHICLE_COLUMNS), $count, $seed, 'cars', $vehicleYear);
    }

    private function plate(string $scenario, int $seed, int $index): string
    {
        return sprintf('TEST-%s-%08X-%04d', $scenario, $seed, $index + 1);
    }
}
