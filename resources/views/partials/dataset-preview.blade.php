<div class="table-wrap" tabindex="0" aria-label="{{ $caption }} (horizontaal scrollbaar)">
    <table>
        <caption class="sr-only">{{ $caption }}</caption>
        <thead><tr>@foreach ($previewColumns as $column)<th scope="col">{{ $column['name'] }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($previewRows as $record)
                <tr>@foreach ($previewColumns as $column)
                    @php($value = $record[$column['name']] ?? null)
                    <td>{{ is_bool($value) ? ($value ? 'Ja' : 'Nee') : ($value === null || $value === '' ? '—' : $value) }}</td>
                @endforeach</tr>
            @endforeach
        </tbody>
    </table>
</div>
