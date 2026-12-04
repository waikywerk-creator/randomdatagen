<!doctype html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Gekoppelde datasets — Nepdata-generator</title>
    <link rel="stylesheet" href="{{ asset('dataset-generator.css') }}">
</head>
<body>
@php
    $definition = $scenarios[$scenario];
    $current = array_replace($options, old());
    $omitted = is_array($current['omit'] ?? null) ? $current['omit'] : [];
    $repeat = in_array($current['repeat'] ?? true, [true, 1, '1'], true);
@endphp
<main class="page">
    <nav class="generator-nav" aria-label="Type dataset">
        <a href="{{ route('generator.index') }}">Eén tabel</a>
        <a href="{{ route('related.index') }}" aria-current="page">Gekoppelde datasets</a>
    </nav>
    <header class="related-header">
        <h1>Gekoppelde datasets</h1>
        <p class="intro">Genereer tabellen in één keer en koppel ze op gedeelde waarden, zoals een klantnummer of een kenteken.</p>
    </header>
    <nav class="scenario-nav" aria-label="Scenario">
        @foreach ($scenarios as $key => $entry)
            <a class="secondary" href="{{ route('related.index', ['scenario' => $key]) }}" @if ($key === $scenario) aria-current="page" @endif>{{ $entry['label'] }}</a>
        @endforeach
    </nav>

    @if ($errors->any())
        <div class="error-summary" role="alert">
            <strong>Controleer je instellingen</strong>
            <ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST" action="{{ route('related.download', ['scenario' => $scenario]) }}">
        @csrf
        <div class="layout">
            <aside class="card config" aria-labelledby="related-settings">
                <h2 id="related-settings">{{ $definition['label'] }}</h2>
                <p class="hint">{{ $definition['description'] }}</p>
                @if (isset($definition['reference_time']) && ! isset($definition['default_period']))
                    <p class="hint">Peilmoment {{ \Carbon\CarbonImmutable::parse($definition['reference_time'])->format('d-m-Y H:i') }}.</p>
                @endif
                @if (isset($definition['default_period']))
                    <div class="field">
                        <label for="related-period">Periode</label>
                        <select id="related-period" name="period">
                            @foreach (\App\Services\Support\DealershipPeriod::OPTIONS as $key => $label)
                                <option value="{{ $key }}" @selected(($current['period'] ?? $definition['default_period']) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="related-period-date">Datum in de periode</label>
                        <input id="related-period-date" name="period_date" type="date" min="{{ \App\Services\Support\DealershipPeriod::EARLIEST_DATE }}" max="{{ \App\Services\Support\DealershipPeriod::LATEST_DATE }}" value="{{ is_string($current['period_date'] ?? null) ? $current['period_date'] : $definition['default_period_date'] }}" aria-describedby="related-period-hint" required>
                        <span class="hint" id="related-period-hint">Kies een datum in de gewenste kalenderweek, kalendermaand of het kalenderjaar. De week begint op maandag.</span>
                    </div>
                @endif
                <div class="field">
                    <label for="related-count">{{ $definition['count_label'] }}</label>
                    <input id="related-count" name="count" type="number" min="1" max="{{ $definition['max_count'] }}" step="1" required value="{{ is_scalar($current['count']) ? $current['count'] : 20 }}" aria-describedby="related-count-hint">
                    <span class="hint" id="related-count-hint">1 t/m {{ number_format($definition['max_count'], 0, ',', '.') }}.</span>
                </div>
                <div class="field">
                    <label for="related-format">Bestandsformaat</label>
                    <select id="related-format" name="format">
                        @foreach (['xlsx' => 'Excel met meerdere werkbladen', 'csv' => 'Losse CSV-bestanden in een ZIP', 'json' => 'JSON met alle tabellen'] as $key => $label)
                            <option value="{{ $key }}" @selected(($current['format'] ?? '') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($definition['repeated_columns'] ?? false)
                    <div class="field">
                        <label for="related-repeat">Overlappende kolommen</label>
                        <select id="related-repeat" name="repeat" aria-describedby="related-repeat-hint">
                            <option value="1" @selected($repeat)>Herkenbare kolommen herhalen</option>
                            <option value="0" @selected(! $repeat)>Alleen koppelvelden herhalen</option>
                        </select>
                        <span class="hint" id="related-repeat-hint">Herhaal bijvoorbeeld klantnaam of model in meerdere bestanden. De waarden komen uit dezelfde rij in de brontabel.</span>
                    </div>
                @endif
                <details class="advanced" @if (filled($current['seed'] ?? null)) open @endif>
                    <summary>Herhaalbare data</summary>
                    <div class="field">
                        <label for="related-seed">Seed (optioneel)</label>
                        <input id="related-seed" name="seed" type="number" min="0" max="2147483647" step="1" value="{{ is_scalar($current['seed'] ?? null) ? $current['seed'] : '' }}" placeholder="Automatisch">
                        <span class="hint">Dezelfde seed en instellingen geven dezelfde data. Na een voorbeeld staat de gebruikte seed hier ingevuld.</span>
                    </div>
                </details>
                <button class="primary" type="submit">Genereer en download <span aria-hidden="true">↓</span></button>
                <button class="secondary preview-button" type="submit" formaction="{{ route('related.preview', ['scenario' => $scenario]) }}#related-preview-title">Eerst een voorbeeld bekijken</button>
            </aside>

            <section class="card related-tables" aria-labelledby="related-tables-title">
                <h2 id="related-tables-title">Tabellen en koppelingen</h2>
                <p class="hint">{{ $definition['joins'] }}</p>
                @foreach ($definition['tables'] as $name => $table)
                    @php($hidden = is_array($omitted[$name] ?? null) ? $omitted[$name] : [])
                    <details class="related-table" @if ($hidden) open @endif>
                        <summary>{{ $table['title'] }}</summary>
                        <p class="hint">{{ $table['description'] }}</p>
                        <p class="hint">Vaste kolommen: <code>{{ implode(', ', $table['required']) }}</code></p>
                        @if ($table['repeated'])
                            <p class="hint">Herkenbare kolommen uit andere tabellen: <code>{{ implode(', ', $table['repeated']) }}</code></p>
                        @endif
                        <fieldset class="omit-fields">
                            <legend>Kolommen die je wilt weglaten</legend>
                            @foreach (array_diff(array_keys($table['columns']), $table['required']) as $field)
                                <label><input type="checkbox" name="omit[{{ $name }}][]" value="{{ $field }}" @checked(in_array($field, $hidden, true))> <code>{{ $field }}</code></label>
                            @endforeach
                        </fieldset>
                    </details>
                @endforeach
            </section>
        </div>
    </form>

    @if ($tables)
        <section aria-labelledby="related-preview-title" class="related-preview">
            <h2 id="related-preview-title">Voorbeeld per tabel</h2>
            @if ($period)
                <p class="hint">{{ $period->description() }}</p>
                <p class="hint">Eerdere inkoopkosten en afspraken voor na de periode blijven zichtbaar als context. In Factuurregels en Voertuigkosten zie je aan <code>in_periode</code> welke regels in het gekozen tijdvak vallen.</p>
            @endif
            @foreach ($tables as $table)
                <article class="card preview">
                    <header class="section-head">
                        <div>
                            <h3>{{ $table['title'] }}</h3>
                            <p class="hint">Eerste {{ min(5, count($table['records'])) }} van {{ count($table['records']) }} rijen.</p>
                        </div>
                    </header>
                    @include('partials.dataset-preview', ['caption' => 'Voorbeeld: '.$table['title'], 'previewRows' => array_slice($table['records'], 0, 5), 'previewColumns' => $table['columns']])
                </article>
            @endforeach
        </section>
    @endif
    <footer class="page-footer">Synthetische gegevens · Excel, CSV en JSON</footer>
</main>
</body>
</html>
