<?php

namespace Tests\Feature;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DealershipDatasetEndpointsTest extends TestCase
{
    private const URL = '/gekoppelde-datasets/autobedrijf';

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
