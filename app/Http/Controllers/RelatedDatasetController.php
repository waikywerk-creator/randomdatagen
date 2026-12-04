<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateRelatedDatasetRequest;
use App\Services\DatasetExporter;
use App\Services\RelatedDatasetGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RelatedDatasetController extends Controller
{
    public function __construct(
        private readonly RelatedDatasetGenerator $generator,
        private readonly DatasetExporter $exporter,
    ) {}

    public function index(string $scenario = 'registraties'): View
    {
        return $this->view($scenario, ['count' => 20, 'seed' => null, 'format' => 'xlsx', 'omit' => [], 'repeat' => true]);
    }

    public function preview(GenerateRelatedDatasetRequest $request, string $scenario): View
    {
        $options = $request->options();

        return $this->view($scenario, $options, $this->generate($scenario, $options));
    }

    public function download(GenerateRelatedDatasetRequest $request, string $scenario): StreamedResponse|JsonResponse
    {
        $options = $request->options();
        $tables = $this->generate($scenario, $options);
        $filename = 'nepdata_'.$scenario.'_seed-'.$options['seed'];
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store'];

        if ($options['format'] === 'json') {
            return response()->json([
                'meta' => ['scenario' => $scenario, 'seed' => $options['seed'], 'count' => $options['count'], 'synthetic' => true, 'repeated_columns' => $options['repeat']],
                'tables' => $tables,
            ], 200, $headers + ['Content-Disposition' => 'attachment; filename="'.$filename.'.json"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($options['format'] === 'csv') {
            return response()->streamDownload(fn () => $this->exporter->csvZip($tables), $filename.'.zip', $headers + ['Content-Type' => 'application/zip']);
        }

        return response()->streamDownload(fn () => $this->exporter->xlsxTables($tables), $filename.'.xlsx', $headers + [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function generate(string $scenario, array $options): array
    {
        return $this->generator->generate($scenario, $options['count'], $options['seed'], $options['omit'], $options['repeat']);
    }

    private function view(string $scenario, array $options, array $tables = []): View
    {
        return view('related-datasets', [
            'scenario' => $scenario, 'scenarios' => config('related_datasets'), 'options' => $options, 'tables' => $tables,
        ]);
    }
}
