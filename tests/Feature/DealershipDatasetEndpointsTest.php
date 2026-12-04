<?php

namespace Tests\Feature;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DealershipDatasetEndpointsTest extends TestCase
{
    private const URL = '/gekoppelde-datasets/autobedrijf';

    #[DataProvider('calendarPeriods')]
    public function test_calendar_period_controls_dates_and_occupancy(string $type, string $date, string $from, string $to, int $buckets, int $days): void
    {
        $input = ['count' => 12, 'seed' => 30, 'format' => 'json', 'period' => $type, 'period_date' => $date];
        $preview = $this->post(self::URL.'/preview', $input)->assertOk();
        $response = $this->post(self::URL.'/download', $input)->assertOk()
            ->assertJsonPath('meta.period', ['type' => $type, 'from' => $from, 'to' => $to]);
        $tables = $response->json('tables');
        $this->assertEquals($preview->viewData('tables'), $tables);
        $this->assertStringContainsString("_{$type}_{$from}_{$to}_seed-30", $response->headers->get('Content-Disposition'));

        $invoiceRows = $tables['factuurregels']['records'];
        $this->assertNotEmpty($invoiceRows);
        foreach ($invoiceRows as $row) {
            $this->assertTrue($row['in_periode']);
            $this->assertGreaterThanOrEqual($from, $row['factuurdatum']);
            $this->assertLessThanOrEqual($to, $row['factuurdatum']);
        }
        $costRows = collect($tables['voertuigkosten']['records']);
        $this->assertTrue($costRows->contains(fn (array $row) => $row['in_periode']));
        $this->assertTrue($costRows->contains(fn (array $row) => ! $row['in_periode'] && $row['kostendatum'] < $from));

        $rentals = collect($tables['verhuur']['records'])->groupBy('voertuig_id');
        $occupancy = collect($tables['verhuur_bezetting']['records'])->groupBy('voertuig_id');
        foreach ($occupancy as $vehicleId => $rows) {
            $this->assertCount($buckets, $rows);
            $this->assertSame($from, $rows->first()['periode_vanaf']);
            $this->assertSame($to, $rows->last()['periode_tot_en_met']);
            $this->assertSame($days, $rows->sum('kalenderdagen'));
            $this->assertSame($rentals[$vehicleId]->sum('gebruikte_dagen'), $rows->sum('verhuurde_dagen'));
        }
    }

    public static function calendarPeriods(): array
    {
        return [
            'week across New Year' => ['week', '2026-01-04', '2025-12-29', '2026-01-04', 1, 7],
            'month in leap year' => ['month', '2024-02-29', '2024-02-01', '2024-02-29', 1, 29],
            'leap year' => ['year', '2024-06-30', '2024-01-01', '2024-12-31', 12, 366],
        ];
    }

    public function test_invalid_period_input_is_returned_to_the_form(): void
    {
        $input = ['count' => 1, 'seed' => 30, 'format' => 'xlsx'];
        $this->post(self::URL.'/download', $input + ['period' => 'quarter', 'period_date' => '2025-02-29'])
            ->assertRedirect(self::URL)->assertSessionHasErrors(['period', 'period_date']);
        $this->get(self::URL)->assertOk()->assertSee('Datum in de periode');
    }

    public function test_dealership_transactions_reconcile_to_invoices_costs_and_master_data(): void
    {
        $tables = $this->post(self::URL.'/download', ['count' => 28, 'seed' => 30, 'format' => 'json'])
            ->assertOk()->assertJsonCount(12, 'tables')->json('tables');
        $rows = collect($tables)->map(fn (array $table) => collect($table['records']));
        $keys = [
            'voertuig_id' => $rows['voertuigen']->keyBy('voertuig_id'), 'klantnummer' => $rows['klanten']->keyBy('klantnummer'),
            'vestiging_id' => $rows['vestigingen']->keyBy('vestiging_id'), 'bron_id' => $rows['bronsystemen']->keyBy('bron_id'),
            'voorraad_id' => $rows['voorraad']->keyBy('voorraad_id'), 'lead_id' => $rows['leads']->keyBy('lead_id'),
            'order_id' => $rows['verkooporders']->keyBy('order_id'), 'werkorder_id' => $rows['werkorders']->keyBy('werkorder_id'),
            'huur_id' => $rows['verhuur']->keyBy('huur_id'),
        ];
        foreach ($rows as $name => $records) {
            foreach ($records as $record) {
                $this->assertSame(array_column($tables[$name]['columns'], 'name'), array_keys($record));
                foreach ($keys as $field => $index) {
                    if (isset($record[$field])) {
                        $this->assertTrue($index->has($record[$field]), "$name.$field references an unknown row");
                    }
                }
                foreach (['kenteken', 'merk', 'model'] as $field) {
                    if (isset($record['voertuig_id'], $record[$field])) {
                        $this->assertSame($keys['voertuig_id'][$record['voertuig_id']][$field], $record[$field]);
                    }
                }
                if (isset($record['klantnaam'], $record['klantnummer'])) {
                    $this->assertSame($keys['klantnummer'][$record['klantnummer']]['klantnaam'], $record['klantnaam']);
                }
                if (isset($record['vestigingsnaam'], $record['vestiging_id'])) {
                    $this->assertSame($keys['vestiging_id'][$record['vestiging_id']]['vestigingsnaam'], $record['vestigingsnaam']);
                }
                foreach (['ophaal', 'inlever'] as $role) {
                    if (isset($record[$role.'_vestiging_id'])) {
                        $this->assertSame($keys['vestiging_id'][$record[$role.'_vestiging_id']]['vestigingsnaam'], $record[$role.'_vestigingsnaam']);
                    }
                }
            }
        }

        $this->assertTrue($rows['leads']->contains(fn ($lead) => $lead['leadstatus'] === 'Open' && $lead['eerste_reactie_op'] === null));
        $this->assertTrue($rows['verkooporders']->contains(fn ($order) => $order['lead_id'] === null && $order['orderstatus'] === 'Afgeleverd'));
        $this->assertTrue($rows['voorraad']->contains(fn ($stock) => $stock['voorraaddagen'] > 90 && $stock['gebonden_inkoopwaarde_ex_btw'] > 0));
        $this->assertTrue($rows['factuurregels']->contains(fn ($row) => $row['regelsoort'] === 'Korting' && $row['bedrag_ex_btw'] < 0));
        $this->assertTrue($rows['werkorders']->where('verkochte_uren', '>', 0)->groupBy('klantnummer')->contains(fn ($visits) => $visits->count() > 1));

        foreach ($rows['factuurregels'] as $line) {
            $links = array_filter([$line['order_id'], $line['werkorder_id'], $line['huur_id']]);
            $this->assertCount(1, $links);
        }

        foreach (['verkooporders' => 'order_id', 'werkorders' => 'werkorder_id', 'verhuur' => 'huur_id'] as $table => $id) {
            $invoices = $rows['factuurregels']->whereNotNull($id)->groupBy($id);
            $costColumn = $id === 'order_id' ? 'voorraad_id' : $id;
            $costs = $rows['voertuigkosten']->whereNotNull($costColumn)->groupBy($costColumn);
            foreach ($rows[$table] as $entry) {
                $this->assertEquals($entry['omzet_ex_btw'], round($invoices->get($entry[$id], collect())->sum('bedrag_ex_btw'), 2));
                if ($entry['directe_marge_ex_btw'] !== null) {
                    $this->assertEquals($entry['directe_kosten_ex_btw'], round($costs->get($entry[$costColumn], collect())->sum('bedrag_ex_btw'), 2));
                    $this->assertEquals($entry['directe_marge_ex_btw'], round($entry['omzet_ex_btw'] - $entry['directe_kosten_ex_btw'], 2));
                }
                if (isset($entry['lead_id'])) {
                    $lead = $keys['lead_id'][$entry['lead_id']];
                    $this->assertSame($lead['klantnummer'], $entry['klantnummer']);
                    $this->assertSame($lead['voertuig_id'], $entry['voertuig_id']);
                    $this->assertLessThan($entry['orderdatum'], substr($lead['offerte_op'], 0, 10));
                }
            }
        }
    }

    public function test_rental_usage_matches_monthly_occupancy_and_includes_active_rentals(): void
    {
        $tables = $this->post(self::URL.'/download', ['count' => 12, 'seed' => 10, 'format' => 'json'])->assertOk()->json('tables');
        $rentals = collect($tables['verhuur']['records'])->groupBy('voertuig_id');
        $availability = collect($tables['verhuur_bezetting']['records'])->groupBy('voertuig_id');
        foreach ($rentals as $vehicle => $contracts) {
            $previous = null;
            foreach ($contracts as $contract) {
                if ($previous !== null) {
                    $this->assertNotNull($previous['werkelijke_eindtijd']);
                    $this->assertGreaterThanOrEqual($previous['werkelijke_eindtijd'], $contract['starttijd']);
                    $this->assertSame($previous['inlever_vestiging_id'], $contract['ophaal_vestiging_id']);
                }
                $this->assertEquals($contract['omzet_ex_btw'], $contract['dagtarief_ex_btw'] * $contract['gefactureerde_dagen']);
                $previous = $contract;
            }

            $months = $availability[$vehicle];
            $this->assertSame($contracts->sum('gebruikte_dagen'), $months->sum('verhuurde_dagen'));
            foreach ($months as $month) {
                $start = new DateTimeImmutable($month['maand']);
                $this->assertSame((int) $start->format('t'), $month['kalenderdagen']);
                $this->assertSame($month['kalenderdagen'] - $month['werkplaatsdagen'], $month['beschikbare_dagen']);
                $this->assertLessThanOrEqual($month['beschikbare_dagen'], $month['verhuurde_dagen']);
                $this->assertEquals(round(100 * $month['verhuurde_dagen'] / $month['beschikbare_dagen'], 2), $month['bezetting_pct']);
            }
        }
        $this->assertTrue($rentals->flatten(1)->contains(fn ($row) => $row['huurstatus'] === 'Lopend' && $row['gebruikte_dagen'] > 0 && $row['gefactureerde_dagen'] === 0));
    }

    public function test_overlap_selection_changes_the_exported_columns_and_preserves_links(): void
    {
        $this->get(self::URL)->assertOk()->assertSee('Overlappende kolommen');
        $input = ['count' => 3, 'seed' => 10];
        $withOverlap = $this->post(self::URL.'/download', $input + ['format' => 'json', 'omit' => ['leads' => ['klantnaam']]])->assertOk()->json('tables');
        $this->assertArrayNotHasKey('klantnaam', $withOverlap['leads']['records'][0]);
        $this->assertArrayHasKey('klantnaam', $withOverlap['verkooporders']['records'][0]);
        $compact = $input + ['repeat' => '0'];
        $preview = $this->post(self::URL.'/preview', $compact + ['format' => 'xlsx'])->assertOk()->viewData('tables');
        $this->assertArrayNotHasKey('kenteken', $preview['verkooporders']['records'][0]);
        $this->assertSame($withOverlap['verkooporders']['records'][0]['voertuig_id'], $preview['verkooporders']['records'][0]['voertuig_id']);
        $this->assertSame($withOverlap['voertuigen']['records'][0]['kenteken'], $preview['voertuigen']['records'][0]['kenteken']);

        $xlsx = $this->post(self::URL.'/download', $compact + ['format' => 'xlsx'])->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'test-dealer-');
        $book = null;
        try {
            file_put_contents($path, $xlsx->streamedContent());
            $book = IOFactory::load($path);
            $this->assertSame(array_column($preview, 'title'), $book->getSheetNames());
            $this->assertSame(DataType::TYPE_NUMERIC, $book->getSheetByName('Verhuurbezetting')->getCell('D2')->getDataType());
            $sheet = $book->getSheetByName('Verkooporders');
            $this->assertSame(array_column($preview['verkooporders']['columns'], 'name'), $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0]);
        } finally {
            $book?->disconnectWorksheets();
            unlink($path);
        }
    }
}
