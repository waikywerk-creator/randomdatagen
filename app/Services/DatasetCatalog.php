<?php

namespace App\Services;

class DatasetCatalog
{
    public function types(): array
    {
        return config('datasets.types');
    }

    public function presets(): array
    {
        return config('datasets.presets');
    }

    public function countSettings(?string $dataset = null): array
    {
        return $this->presets()[$dataset]['count_settings'] ?? [
            'label' => 'Aantal rijen', 'unit' => 'rijen', 'max' => config('datasets.max_rows'),
        ];
    }

    public function defaults(): array
    {
        return [
            'dataset' => 'people',
            'count' => 100,
            'seed' => null,
            'format' => 'xlsx',
            'columns' => $this->presets()['people']['columns'],
        ];
    }
}
