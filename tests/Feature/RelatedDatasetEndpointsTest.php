<?php

namespace Tests\Feature;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

class RelatedDatasetEndpointsTest extends TestCase
{
    public function test_an_owner_can_be_traced_to_a_source_and_preview_matches_download(): void
    {
        $this->get('/')->assertOk()->assertSee('Gekoppelde datasets');
        $this->get('/gekoppelde-datasets')->assertOk()->assertSee('Klanten, auto’s en bronsystemen');
        $input = ['count' => 12, 'format' => 'json', 'omit' => ['klanten' => ['telefoon']]];
        $preview = $this->post('/gekoppelde-datasets/registraties/preview', $input)->assertOk()->assertSee('Voorbeeld per tabel');
        $seed = $preview->viewData('options')['seed'];
        $download = $this->post('/gekoppelde-datasets/registraties/download', $input + ['seed' => $seed])
            ->assertOk()->assertJsonPath('meta.seed', $seed);
        $tables = $download->json('tables');
        $this->assertSame($preview->viewData('tables'), $tables);

        $customers = collect($tables['klanten']['records'])->keyBy('klantnummer');
        $vehicles = collect($tables['voertuigen']['records'])->keyBy('voertuig_id');
        $systems = collect($tables['bronsystemen']['records'])->keyBy('bron_id');
        $byOwner = collect($tables['registraties']['records'])->groupBy('klantnummer');
        $this->assertCount(12, $customers);
        $this->assertCount(12, $byOwner);
        $this->assertSame($byOwner->flatten(1)->count(), $vehicles->count());
        foreach ($byOwner as $owner => $registrations) {
            $this->assertArrayNotHasKey('telefoon', $customers[$owner]);
            $this->assertArrayNotHasKey('bron_id', $customers[$owner]);
            $this->assertLessThanOrEqual(3, $registrations->count());
            $sources = $registrations->map(function ($registration) use ($vehicles, $systems) {
                $vehicle = $vehicles[$registration['voertuig_id']];
                $this->assertSame($registration['kenteken'], $vehicle['kenteken']);
                $this->assertStringStartsWith('TEST-', $vehicle['kenteken']);

                return $systems[$vehicle['bron_id']]['systeemnaam'];
            });
            $this->assertCount(1, $sources->unique());
        }
    }

    public function test_rental_times_and_links_are_consistent_with_the_contract_status(): void
    {
        $tables = $this->post('/gekoppelde-datasets/verhuur/download', ['count' => 25, 'seed' => 7, 'format' => 'json'])
            ->assertOk()->assertJsonCount(25, 'tables.verhuur.records')->json('tables');
        $vehicles = collect($tables['voertuigen']['records'])->keyBy('voertuig_id');
        $companies = collect($tables['bedrijven']['records'])->keyBy('bedrijf_id');
        $branches = collect($tables['vestigingen']['records'])->keyBy('vestiging_id');
        $reference = config('related_datasets.verhuur.reference_time');
        $rentals = collect($tables['verhuur']['records']);
        $this->assertCount(3, $rentals->pluck('huurstatus')->unique());
        $this->assertCount(25, $rentals->pluck('huur_id')->unique());
        $this->assertLessThan(25, $rentals->pluck('bedrijf_id')->unique()->count());

        foreach ($rentals->groupBy('voertuig_id') as $vehicleId => $contracts) {
            $previous = null;
            foreach ($contracts as $contract) {
                $this->assertSame($vehicles[$vehicleId]['kenteken'], $contract['kenteken']);
                $this->assertTrue($companies->has($contract['bedrijf_id']));
                $this->assertTrue($branches->has($contract['ophaal_vestiging_id']));
                $this->assertTrue($branches->has($contract['inlever_vestiging_id']));
                $this->assertGreaterThan($contract['starttijd'], $contract['geplande_eindtijd']);
                if ($previous !== null) {
                    $this->assertNotNull($previous['werkelijke_eindtijd']);
                    $this->assertGreaterThan($previous['werkelijke_eindtijd'], $contract['starttijd']);
                    $this->assertSame($previous['inlever_vestiging_id'], $contract['ophaal_vestiging_id']);
                }

                if ($contract['huurstatus'] === 'Afgerond') {
                    $this->assertGreaterThan($contract['starttijd'], $contract['werkelijke_eindtijd']);
                    $this->assertLessThan($reference, $contract['werkelijke_eindtijd']);
                } else {
                    $this->assertNull($contract['werkelijke_eindtijd']);
                    $this->assertGreaterThan($reference, $contract['geplande_eindtijd']);
                    $this->assertSame($contract['huurstatus'] === 'Lopend', $contract['starttijd'] < $reference);
                }
                $previous = $contract;
            }
        }
    }

    public function test_csv_zip_and_excel_export_the_same_linked_tables(): void
    {
        $url = '/gekoppelde-datasets/verhuur/download';
        $input = ['count' => 9, 'seed' => 7];
        $tables = $this->post($url, $input + ['format' => 'json'])->assertOk()->json('tables');
        $csv = $this->post($url, $input + ['format' => 'csv'])->assertOk()->assertHeader('Content-Type', 'application/zip');
        $excel = $this->post($url, $input + ['format' => 'xlsx'])->assertOk();
        $zipPath = tempnam(sys_get_temp_dir(), 'test-csv-');
        $xlsxPath = tempnam(sys_get_temp_dir(), 'test-xlsx-');
        $zip = new ZipArchive;
        $book = null;
        try {
            file_put_contents($zipPath, $csv->streamedContent());
            file_put_contents($xlsxPath, $excel->streamedContent());
            $this->assertTrue($zip->open($zipPath));
            $book = IOFactory::load($xlsxPath);
            $this->assertSame(array_column($tables, 'title'), $book->getSheetNames());
            $this->assertSame(count($tables), $zip->numFiles);
            foreach ($tables as $name => $table) {
                $sheet = $book->getSheetByName($table['title']);
                $headers = array_column($table['columns'], 'name');
                $this->assertSame($headers, $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0]);
                $this->assertSame(count($table['records']) + 1, $sheet->getHighestRow());
                $this->assertSame($table['records'][0][$headers[0]], $sheet->getCell('A2')->getValue());

                $stream = $zip->getStream($name.'.csv');
                $this->assertIsResource($stream);
                try {
                    $this->assertSame("\xEF\xBB\xBF", fread($stream, 3));
                    $this->assertSame($headers, fgetcsv($stream, separator: ';', escape: ''));
                    foreach ($table['records'] as $record) {
                        $this->assertSame(array_map(fn ($field) => $field === 'telefoon' ? "'".$record[$field] : (string) $record[$field], $headers), fgetcsv($stream, separator: ';', escape: ''));
                    }
                    $this->assertFalse(fgetcsv($stream, separator: ';', escape: ''));
                } finally {
                    fclose($stream);
                }
            }
            $this->assertSame(DataType::TYPE_NUMERIC, $book->getSheetByName('Verhuur')->getCell('H2')->getDataType());
        } finally {
            $book?->disconnectWorksheets();
            if ($zip->filename !== '') {
                $zip->close();
            }
            unlink($zipPath);
            unlink($xlsxPath);
        }
    }

    public function test_keys_and_unknown_columns_cannot_be_omitted(): void
    {
        $url = '/gekoppelde-datasets/verhuur/download';
        $input = ['count' => 1, 'seed' => 0, 'format' => 'csv'];
        $this->post($url, $input + ['omit' => ['verhuur' => ['bedrijf_id']]])
            ->assertRedirect('/gekoppelde-datasets/verhuur')->assertSessionHasErrors('omit.verhuur.0');
        $this->post($url, $input + ['omit' => ['verhuur' => ['onbekend']]])
            ->assertRedirect('/gekoppelde-datasets/verhuur')->assertSessionHasErrors('omit.verhuur.0');
        $this->post($url, $input + ['omit' => ['onbekend' => ['merk']]])
            ->assertRedirect('/gekoppelde-datasets/verhuur')->assertSessionHasErrors('omit');
    }
}
