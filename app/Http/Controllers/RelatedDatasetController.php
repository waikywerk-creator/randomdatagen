<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateRelatedDatasetRequest;
use App\Services\DatasetExporter;
use App\Services\RelatedDatasetGenerator;
use App\Services\Support\DealershipPeriod;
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
        $options = ['count' => 20, 'seed' => null, 'format' => 'xlsx', 'omit' => [], 'repeat' => true];
        $definition = config('related_datasets')[$scenario];
        if (isset($definition['default_period'])) {
            $options += ['period' => $definition['default_period'], 'period_date' => $definition['default_period_date']];
        }

        return $this->view($scenario, $options, $this->period($scenario, $options));
    }

    public function preview(GenerateRelatedDatasetRequest $request, string $scenario): View
    {
        $options = $request->options();
        $period = $this->period($scenario, $options);

        return $this->view($scenario, $options, $period, $this->generate($scenario, $options, $period));
    }

    public function download(GenerateRelatedDatasetRequest $request, string $scenario): StreamedResponse|JsonResponse
    {
        $options = $request->options();
        $period = $this->period($scenario, $options);
        $tables = $this->generate($scenario, $options, $period);
        $periodSuffix = $period ? '_'.implode('_', $period->metadata()) : '';
        $filename = 'nepdata_'.$scenario.$periodSuffix.'_seed-'.$options['seed'];
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store'];

        if ($options['format'] === 'json') {
            return response()->json([
                'meta' => [
                    'scenario' => $scenario, 'seed' => $options['seed'], 'count' => $options['count'],
                    'synthetic' => true, 'repeated_columns' => $options['repeat'],
                    ...($period ? ['period' => $period->metadata()] : []),
                ],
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

    private function period(string $scenario, array $options): ?DealershipPeriod
    {
        $definition = config('related_datasets')[$scenario];
        if (! isset($definition['default_period']) || ! (isset($options['period']) || isset($options['period_date']))) {
            return null;
        }

        return new DealershipPeriod(
            $options['period'] ?? $definition['default_period'],
            $options['period_date'] ?? $definition['default_period_date'],
        );
    }

    private function generate(string $scenario, array $options, ?DealershipPeriod $period): array
    {
        return $this->generator->generate($scenario, $options['count'], $options['seed'], $options['omit'], $options['repeat'], $period);
    }

    private function view(string $scenario, array $options, ?DealershipPeriod $period, array $tables = []): View
    {
        return view('related-datasets', [
            'scenario' => $scenario, 'scenarios' => config('related_datasets'), 'options' => $options, 'tables' => $tables, 'period' => $period,
        ]);
    }
}
