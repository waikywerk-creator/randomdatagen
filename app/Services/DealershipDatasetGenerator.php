<?php

namespace App\Services;

use App\Services\Support\DealershipPeriod;
use App\Services\Support\DeterministicRandom;
use DateTimeImmutable;
use DateTimeZone;

class DealershipDatasetGenerator
{
    private const DATE = 'Y-m-d';

    private const TIME = 'Y-m-d H:i:s';

    public function __construct(private readonly CustomerGenerator $customers) {}

    public function generate(int $occasionCount, int $seed, array $fleet, ?DealershipPeriod $period = null): array
    {
        $reference = $period?->end ?? new DateTimeImmutable(config('related_datasets.autobedrijf.reference_time'), new DateTimeZone('UTC'));
        $random = new DeterministicRandom($seed);
        $branches = [
            ['vestiging_id' => 'VES-01', 'vestigingsnaam' => 'Autozaak Den Haag Oost', 'plaats' => 'Den Haag'],
            ['vestiging_id' => 'VES-02', 'vestigingsnaam' => 'Autozaak Leiden Zuid', 'plaats' => 'Leiden'],
            ['vestiging_id' => 'VES-03', 'vestigingsnaam' => 'Autozaak Rotterdam Noord', 'plaats' => 'Rotterdam'],
        ];
        $customers = $this->customerRows($occasionCount, $seed);
        $tables = [
            'bronsystemen' => [
                ['bron_id' => 'CRM', 'systeemnaam' => 'Sales CRM', 'domein' => 'Leads'],
                ['bron_id' => 'DMS', 'systeemnaam' => 'Dealeradministratie', 'domein' => 'Voorraad, verkoop en werkplaats'],
                ['bron_id' => 'FIN', 'systeemnaam' => 'Financiële administratie', 'domein' => 'Facturen en kosten'],
                ['bron_id' => 'RENT', 'systeemnaam' => 'Verhuurplanning', 'domein' => 'Huurcontracten en bezetting'],
            ],
            'vestigingen' => $branches,
            'klanten' => $customers,
            'voertuigen' => [], 'voorraad' => [], 'leads' => [], 'verkooporders' => [], 'werkorders' => [],
            'verhuur' => [], 'verhuur_bezetting' => [], 'factuurregels' => [], 'voertuigkosten' => [],
        ];

        foreach ($fleet as $index => $vehicle) {
            $isOccasion = $index < $occasionCount;
            $vehicle += [
                'kenteken' => sprintf('TEST-A-%08X-%04d', $seed, $index + 1),
                'vestiging_id' => $branches[$index % count($branches)]['vestiging_id'],
                'inzet' => $isOccasion ? 'Occasion' : 'Huurvloot',
                'bron_id' => 'DMS',
            ];
            $tables['voertuigen'][] = $vehicle;

            if ($isOccasion) {
                $this->generateSale($tables, $vehicle, $customers, $index, $reference, $random, $period);
            } else {
                $this->generateRentals($tables, $vehicle, $customers, $index - $occasionCount, $reference, $random, $period);
            }
        }

        if ($period !== null) {
            $this->markPeriod($tables, $period);
        }

        return $this->withRepeatedColumns($tables);
    }

    private function customerRows(int $occasionCount, int $seed): array
    {
        $profiles = $this->customers->generate(max(3, (int) ceil($occasionCount * 1.5)), 'mixed', $seed);

        return array_map(static fn (array $profile): array => [
            'klantnummer' => $profile['customer_number'],
            'klantnaam' => $profile['company_name'] ?? $profile['full_name'],
            'klanttype' => $profile['customer_type'] === 'business' ? 'Zakelijk' : 'Particulier',
            'contactpersoon' => $profile['contact_full_name'] ?? $profile['full_name'],
            'email' => $profile['email'], 'telefoon' => $profile['phone'],
            'postcode' => $profile['postal_code'], 'plaats' => $profile['city'],
        ], $profiles);
    }

    private function generateSale(array &$tables, array $vehicle, array $customers, int $index, DateTimeImmutable $reference, DeterministicRandom $random, ?DealershipPeriod $period): void
    {
        $orderStatus = ['Afgeleverd', 'Afgeleverd', 'Afgeleverd', 'Afgeleverd', 'Besteld', 'Geannuleerd', null][$index % 7];
        [$orderDate, $delivery] = $this->saleDates($orderStatus, $reference, $random, $period);
        $intake = $orderDate->modify('-'.($period && $index % 3 === 0 ? 3 : $random->integer(8, 135)).' days');
        if ($period !== null) {
            $intake = max($intake, $period->start->setDate($vehicle['bouwjaar'], 1, 1));
        }
        $links = ['voertuig_id' => $vehicle['voertuig_id'], 'vestiging_id' => $vehicle['vestiging_id']];
        $stockLinks = ['voorraad_id' => $this->id('VRA', count($tables['voorraad']))] + $links;
        $purchase = ($random->integer(580, 1860) * 10 + ($vehicle['bouwjaar'] - 2013) * 600) * 100;
        $transport = $random->integer(150, 500) * 100;
        $asking = $purchase + $random->integer(12, 58) * 10000;

        $this->addCost($tables, 'Verkoop', 'Inkoop', $purchase, $intake, $stockLinks);
        $this->addCost($tables, 'Verkoop', 'Transport', $transport, $intake, $stockLinks);
        $prepStart = $intake->modify('+1 day');
        $prep = $this->addWorkOrder($tables, $stockLinks, 'Verkoopklaar maken', 'Verkoop', $prepStart, $prepStart->modify('+1 day'), $random);
        $saleCosts = $purchase + $transport + $prep;
        $tables['voorraad'][] = $stockLinks + [
            'bron_id' => 'DMS', 'voorraadstatus' => match ($orderStatus) {
                'Afgeleverd' => 'Verkocht', 'Besteld' => 'Gereserveerd', default => 'Beschikbaar',
            },
            'inkoopdatum' => $intake->format(self::DATE), 'voorraad_uit_op' => $delivery?->format(self::DATE),
            'voorraaddagen' => $this->days($intake, $delivery ?? $reference), 'vraagprijs_ex_btw' => $this->money($asking),
            'inkoopwaarde_ex_btw' => $this->money($purchase), 'gebonden_inkoopwaarde_ex_btw' => $delivery === null ? $this->money($purchase) : 0,
        ];

        $customer = $customers[$index % count($customers)]['klantnummer'];
        $leadId = null;
        if ($orderStatus !== null && $index % 3 !== 2) {
            [$status, $closed] = match ($orderStatus) {
                'Afgeleverd' => ['Gewonnen', $orderDate],
                'Geannuleerd' => ['Verloren', $orderDate->modify('+2 days')],
                default => ['In behandeling', null],
            };
            $leadId = $this->addLead($tables, $links + ['klantnummer' => $customer], $orderDate->modify('-3 days'), $status, $closed, true, $random);
        }

        if ($index % 4 !== 2) {
            $other = $customers[($index + 1) % count($customers)]['klantnummer'];
            $start = $intake->modify('+3 days');
            if ($period !== null) {
                $start = max($period->start, min($start, $orderDate->modify('-3 days'), $reference->modify('-4 days')));
            }
            $open = $orderStatus === null && $index % 3 !== 2;
            $followedUp = $open ? $index % 4 === 0 : $index % 2 === 0;
            $this->addLead($tables, $links + ['klantnummer' => $other], $start, $open ? 'Open' : 'Verloren', $open ? null : $start->modify('+3 days'), $followedUp, $random);
        }

        if ($orderStatus === null) {
            return;
        }

        $discount = $random->integer(1, 16) * 10000;
        $amount = $asking - $discount;
        $orderLinks = $stockLinks + [
            'order_id' => $this->id('ORD', count($tables['verkooporders'])), 'lead_id' => $leadId, 'klantnummer' => $customer,
        ];
        $tables['verkooporders'][] = $orderLinks + [
            'bron_id' => 'DMS', 'orderdatum' => $orderDate->format(self::DATE), 'orderstatus' => $orderStatus,
            'afleverdatum' => $delivery?->format(self::DATE), 'orderbedrag_ex_btw' => $this->money($amount),
            'omzet_ex_btw' => $delivery ? $this->money($amount) : 0, 'directe_kosten_ex_btw' => $delivery ? $this->money($saleCosts) : 0,
            'directe_marge_ex_btw' => $delivery ? $this->money($amount - $saleCosts) : null,
        ];

        if ($delivery !== null) {
            $this->addInvoice($tables, 'Verkoop', $orderLinks, $delivery, ['Occasion' => $asking, 'Korting' => -$discount]);
            $workLinks = $links + ['klantnummer' => $customer];
            $short = $period?->type === 'week';
            $first = $delivery->modify($short ? '+1 day' : '+9 days')->setTime(8, 0);
            $second = $index % 2 === 0 ? $delivery->modify($short ? '+2 days' : '+20 days') : $reference->modify('+6 days');
            foreach ([['Onderhoud', $first, true], ['Reparatie', $second, $index % 2 === 0]] as [$kind, $start, $completed]) {
                $finish = $start->modify('+7 hours');
                $this->addWorkOrder($tables, $workLinks, $kind, 'Werkplaats', $start, $completed && $finish < $reference ? $finish : null, $random);
            }
        }
    }

    private function saleDates(?string $status, DateTimeImmutable $reference, DeterministicRandom $random, ?DealershipPeriod $period): array
    {
        if ($period === null) {
            $orderDate = match ($status) {
                'Afgeleverd' => $reference->modify('-'.$random->integer(31, 150).' days'),
                'Besteld' => $reference->modify('-2 days'),
                'Geannuleerd' => $reference->modify('-'.$random->integer(8, 24).' days'),
                default => $reference,
            };

            return [$orderDate, $status === 'Afgeleverd' ? $orderDate->modify('+4 days') : null];
        }

        $deliveryDelay = $status === 'Afgeleverd' ? $random->integer(1, $period->type === 'week' ? 2 : 5) : 0;
        $orderDate = match ($status) {
            'Afgeleverd' => $period->start->modify('+'.$random->integer(3, $period->days() - 1 - $deliveryDelay).' days'),
            'Besteld' => $reference->modify('-2 days'),
            'Geannuleerd' => $period->start->modify('+'.$random->integer(3, $period->days() - 3).' days'),
            default => $reference,
        };

        return [$orderDate, $status === 'Afgeleverd' ? $orderDate->modify('+'.$deliveryDelay.' days') : null];
    }

    private function addLead(array &$tables, array $links, DateTimeImmutable $start, string $status, ?DateTimeImmutable $closed, bool $followedUp, DeterministicRandom $random): string
    {
        $id = $this->id('LEAD', count($tables['leads']));
        $responded = $followedUp || $status !== 'Open';
        $responseHours = $responded ? $random->integer(1, 30) : null;
        $tables['leads'][] = $links + [
            'lead_id' => $id, 'bron_id' => 'CRM', 'leadkanaal' => $random->pick(['Website', 'Showroom', 'Autoplatform', 'Telefonisch', 'Campagne']),
            'aangemaakt_op' => $start->format(self::TIME),
            'eerste_reactie_op' => $responded ? $start->modify('+'.$responseHours.' hours')->format(self::TIME) : null,
            'reactietijd_uren' => $responseHours, 'proefrit_op' => $followedUp ? $start->modify('+2 days')->format(self::TIME) : null,
            'offerte_op' => $followedUp ? $start->modify('+54 hours')->format(self::TIME) : null,
            'leadstatus' => $status, 'afgesloten_op' => $closed?->format(self::TIME),
            'verliesreden' => $status === 'Verloren' ? $random->pick(['Andere auto gekozen', 'Budget', 'Geen vervolg']) : null,
        ];

        return $id;
    }

    private function addWorkOrder(array &$tables, array $links, string $kind, string $flow, DateTimeImmutable $start, ?DateTimeImmutable $end, DeterministicRandom $random): int
    {
        $links += ['werkorder_id' => $this->id('WO', count($tables['werkorders'])), 'klantnummer' => null];
        $quarters = $end ? $random->integer(4, 18) : 0;
        $parts = $end ? $random->integer(30, 430) * 100 : 0;
        $labour = $quarters * 1300;
        $invoiced = $end !== null && $flow === 'Werkplaats';
        $invoiceLines = ['Arbeid' => $quarters * 2500, 'Onderdelen' => $parts + intdiv($parts, 4)];
        $revenue = $invoiced ? array_sum($invoiceLines) : 0;
        $tables['werkorders'][] = $links + [
            'bron_id' => 'DMS', 'werksoort' => $kind, 'werkorderstatus' => $end ? 'Afgerond' : 'Gepland',
            'werkplaats_in_op' => $start->format(self::TIME), 'werkplaats_uit_op' => $end?->format(self::TIME),
            'bestede_uren' => $end ? $quarters / 4 : null, 'verkochte_uren' => $invoiced ? $quarters / 4 : 0,
            'omzet_ex_btw' => $this->money($revenue), 'directe_kosten_ex_btw' => $this->money($labour + $parts),
            'directe_marge_ex_btw' => $invoiced ? $this->money($revenue - $labour - $parts) : null,
        ];

        if ($end !== null) {
            $this->addCost($tables, $flow, 'Werkplaatsarbeid', $labour, $end, $links);
            $this->addCost($tables, $flow, 'Onderdelen', $parts, $end, $links);
            if ($invoiced) {
                $this->addInvoice($tables, 'Werkplaats', $links, $end, $invoiceLines);
            }
        }

        return $labour + $parts;
    }

    private function generateRentals(array &$tables, array $vehicle, array $customers, int $index, DateTimeImmutable $reference, DeterministicRandom $random, ?DealershipPeriod $period): void
    {
        $vehicleLinks = ['voertuig_id' => $vehicle['voertuig_id'], 'vestiging_id' => $vehicle['vestiging_id']];
        $maintenanceOffset = match ($period?->type) {
            'week' => $index % 2, 'month' => $index % 4, 'year' => $index % 15, default => 0,
        };
        $maintenanceStart = $period ? $period->start->modify('+'.$maintenanceOffset.' days') : $reference->modify('-84 days');
        $maintenanceDays = $period?->type === 'week' ? 1 : 2;
        $maintenanceEnd = $maintenanceStart->modify('+'.$maintenanceDays.' days');
        $this->addWorkOrder($tables, $vehicleLinks, 'Onderhoud huurvloot', 'Verhuur', $maintenanceStart, $maintenanceEnd, $random);
        $used = [];
        $branch = $vehicle['vestiging_id'];
        $rate = $random->integer(40, 145) * 100;
        $lastStatus = ['Lopend', 'Gereserveerd', 'Afgerond'][$index % 3];
        $contracts = $period !== null ? $this->rentalSchedule($lastStatus, $period, $maintenanceOffset + $maintenanceDays, $random) : [
            ['Afgerond', -$random->integer(61, 68), $random->integer(4, 12)],
            ['Afgerond', -$random->integer(31, 38), $random->integer(4, 12)],
            match ($lastStatus) {
                'Lopend' => [$lastStatus, -$random->integer(2, 5), $random->integer(6, 12)],
                'Gereserveerd' => [$lastStatus, $random->integer(3, 10), $random->integer(3, 12)],
                default => [$lastStatus, -$random->integer(13, 18), $random->integer(4, 9)],
            },
        ];

        foreach ($contracts as $contractIndex => [$status, $offset, $duration]) {
            $start = $reference->modify(sprintf('%+d days', $offset));
            $plannedEnd = $start->modify('+'.$duration.' days');
            $end = $status === 'Afgerond'
                ? ($period ? $plannedEnd : $plannedEnd->modify(sprintf('%+d days', $random->integer(-1, 1))))
                : null;
            $through = match ($status) {
                'Afgerond' => $end, 'Lopend' => $reference, default => $start,
            };
            $daysUsed = $this->days($start, $through);
            $billedDays = $end ? $daysUsed : 0;
            $net = $billedDays * $rate;
            $cleaning = $end ? $random->integer(25, 55) * 100 : 0;
            $variable = $billedDays * 1300;
            $pickup = $branch;
            $branch = $random->pick($tables['vestigingen'])['vestiging_id'];
            $links = [
                'huur_id' => $this->id('HUUR', count($tables['verhuur'])), 'voertuig_id' => $vehicle['voertuig_id'],
                'klantnummer' => $customers[($index + $contractIndex) % count($customers)]['klantnummer'], 'vestiging_id' => $pickup,
            ];
            $tables['verhuur'][] = $links + [
                'bron_id' => 'RENT', 'ophaal_vestiging_id' => $pickup, 'inlever_vestiging_id' => $branch, 'huurstatus' => $status,
                'starttijd' => $start->format(self::TIME), 'geplande_eindtijd' => $plannedEnd->format(self::TIME), 'werkelijke_eindtijd' => $end?->format(self::TIME),
                'gebruikte_dagen' => $daysUsed, 'gefactureerde_dagen' => $billedDays, 'dagtarief_ex_btw' => $this->money($rate),
                'omzet_ex_btw' => $this->money($net), 'omzet_per_verhuurdag_ex_btw' => $end ? $this->money($rate) : null,
                'directe_kosten_ex_btw' => $this->money($cleaning + $variable),
                'directe_marge_ex_btw' => $end ? $this->money($net - $cleaning - $variable) : null,
            ];
            $used[] = [$start, $through];

            if ($end !== null) {
                $this->addInvoice($tables, 'Verhuur', $links, $end, ['Verhuurdagen' => $net]);
                $this->addCost($tables, 'Verhuur', 'Schoonmaak', $cleaning, $end, $links);
                $this->addCost($tables, 'Verhuur', 'Gebruikskosten', $variable, $end, $links);
            }
        }

        for ($month = $period?->start ?? $reference->modify('-3 months'); $month < $reference; $month = $next) {
            $next = $period?->type === 'week' ? $reference : $month->modify('+1 month');
            $calendarDays = $this->days($month, $next);
            $workshopDays = $this->days(max($month, $maintenanceStart), min($next, $maintenanceEnd));
            $available = $calendarDays - $workshopDays;
            $rented = 0;
            foreach ($used as [$from, $to]) {
                $rented += $this->days(max($month, $from), min($next, $to));
            }
            $tables['verhuur_bezetting'][] = $vehicleLinks + [
                'bron_id' => 'RENT', 'maand' => $period?->type === 'week' ? null : $month->format(self::DATE),
                'periode_vanaf' => $month->format(self::DATE), 'periode_tot_en_met' => $next->modify('-1 day')->format(self::DATE),
                'kalenderdagen' => $calendarDays, 'werkplaatsdagen' => $workshopDays,
                'beschikbare_dagen' => $available, 'verhuurde_dagen' => $rented, 'bezetting_pct' => round(100 * $rented / $available, 2),
            ];
        }
    }

    private function rentalSchedule(string $lastStatus, DealershipPeriod $period, int $availableFrom, DeterministicRandom $random): array
    {
        [$slots, $finalDays] = match ($period->type) {
            'week' => [1, 3], 'month' => [2, 7], 'year' => [5, 15],
        };
        $days = $period->days();
        $historicalDays = $days - $availableFrom - $finalDays;
        $contracts = [];

        for ($index = 0; $index < $slots; $index++) {
            $offset = intdiv($index * $historicalDays, $slots);
            $slotDays = intdiv(($index + 1) * $historicalDays, $slots) - $offset;
            $duration = $random->integer(1, min(12, $slotDays));
            $start = $availableFrom + $offset + $random->integer(0, $slotDays - $duration);
            $contracts[] = ['Afgerond', $start - $days, $duration];
        }

        $contracts[] = match ($lastStatus) {
            'Lopend' => [$lastStatus, -$random->integer(1, min(4, $finalDays - 1)), $random->integer(5, 9)],
            'Gereserveerd' => [$lastStatus, $random->integer(1, 8), $random->integer(3, 10)],
            'Afgerond' => [$lastStatus, -$finalDays, $random->integer(1, min(9, $finalDays - 1))],
        };

        return $contracts;
    }

    private function markPeriod(array &$tables, DealershipPeriod $period): void
    {
        $fields = [
            'factuurregels' => ['in_periode' => 'factuurdatum'],
            'voertuigkosten' => ['in_periode' => 'kostendatum'],
            'leads' => ['aangemaakt_in_periode' => 'aangemaakt_op', 'afgesloten_in_periode' => 'afgesloten_op'],
        ];
        $zone = new DateTimeZone('UTC');
        foreach ($fields as $table => $flags) {
            foreach ($tables[$table] as $index => $row) {
                foreach ($flags as $flag => $date) {
                    $tables[$table][$index][$flag] = $row[$date] !== null ? $period->contains(new DateTimeImmutable($row[$date], $zone)) : null;
                }
            }
        }
    }

    private function addInvoice(array &$tables, string $flow, array $links, DateTimeImmutable $date, array $amounts): void
    {
        $invoice = $this->id('FAC', count($tables['factuurregels']));
        $links += ['order_id' => null, 'werkorder_id' => null, 'huur_id' => null];
        foreach ($amounts as $kind => $amount) {
            $tables['factuurregels'][] = $links + [
                'factuurregel_id' => $this->id('REGEL', count($tables['factuurregels'])), 'factuur_id' => $invoice,
                'bron_id' => 'FIN', 'factuurdatum' => $date->format(self::DATE), 'omzetstroom' => $flow,
                'regelsoort' => $kind, 'bedrag_ex_btw' => $this->money($amount),
            ];
        }
    }

    private function addCost(array &$tables, string $flow, string $kind, int $amount, DateTimeImmutable $date, array $links): void
    {
        $tables['voertuigkosten'][] = $links + [
            'voorraad_id' => null, 'werkorder_id' => null, 'huur_id' => null, 'bron_id' => 'FIN',
            'kosten_id' => $this->id('KOST', count($tables['voertuigkosten'])), 'kostendatum' => $date->format(self::DATE),
            'kostenstroom' => $flow, 'kostensoort' => $kind, 'bedrag_ex_btw' => $this->money($amount),
        ];
    }

    private function withRepeatedColumns(array $tables): array
    {
        $vehicles = array_column($tables['voertuigen'], null, 'voertuig_id');
        $customers = array_column($tables['klanten'], 'klantnaam', 'klantnummer');
        $branches = array_column($tables['vestigingen'], 'vestigingsnaam', 'vestiging_id');
        foreach (config('related_datasets.autobedrijf.tables') as $table => $definition) {
            if ($definition['repeated'] === []) {
                continue;
            }
            $fields = array_flip($definition['repeated']);
            foreach ($tables[$table] as $index => $row) {
                $tables[$table][$index] = $row + array_intersect_key([
                    'klantnaam' => $customers[$row['klantnummer'] ?? ''] ?? null,
                    'vestigingsnaam' => $branches[$row['vestiging_id'] ?? ''] ?? null,
                    'ophaal_vestigingsnaam' => $branches[$row['ophaal_vestiging_id'] ?? ''] ?? null,
                    'inlever_vestigingsnaam' => $branches[$row['inlever_vestiging_id'] ?? ''] ?? null,
                ] + $vehicles[$row['voertuig_id']], $fields);
            }
        }

        return $tables;
    }

    private function id(string $prefix, int $index): string
    {
        return sprintf('%s-%05d', $prefix, $index + 1);
    }

    private function days(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return $from < $to ? (int) $from->diff($to)->days : 0;
    }

    private function money(int $cents): int|float
    {
        return $cents / 100;
    }
}
