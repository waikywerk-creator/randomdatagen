<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateRelatedDatasetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $scenario = config('related_datasets')[$this->route('scenario')];
        $rules = [
            'count' => ['required', 'integer', 'min:1', 'max:'.$scenario['max_count']],
            'seed' => ['nullable', 'integer', 'between:0,2147483647'],
            'format' => ['required', Rule::in(['xlsx', 'csv', 'json'])],
            'repeat' => ['sometimes', 'boolean'],
            'omit' => ['sometimes', 'array:'.implode(',', array_keys($scenario['tables']))],
        ];

        foreach ($scenario['tables'] as $name => $table) {
            $optional = array_diff(array_keys($table['columns']), $table['required']);
            $rules['omit.'.$name] = ['sometimes', 'array', 'list', 'max:'.count($optional)];
            $rules['omit.'.$name.'.*'] = ['required', 'string', 'distinct', Rule::in($optional)];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'count.required' => 'Vul een aantal in.',
            'count.integer' => 'Vul een heel getal in voor het aantal.',
            'count.min' => 'Vul een aantal van minimaal 1 in.',
            'count.max' => 'Voor dit scenario kun je maximaal :max records aanvragen.',
            'seed.integer' => 'Gebruik voor de seed een heel getal van 0 t/m 2147483647.',
            'seed.between' => 'Gebruik voor de seed een heel getal van 0 t/m 2147483647.',
            'format.required' => 'Kies Excel, CSV of JSON.',
            'format.in' => 'Kies Excel, CSV of JSON.',
            'repeat.boolean' => 'Kies of je de herkenbare kolommen wilt herhalen.',
            'omit.array' => 'Kies alleen kolommen uit de tabellen van dit scenario.',
            'omit.*.*.in' => 'Je kunt alleen optionele kolommen weglaten.',
        ];
    }

    public function options(): array
    {
        $options = $this->validated();
        $options['count'] = (int) $options['count'];
        $options['seed'] = isset($options['seed']) ? (int) $options['seed'] : random_int(0, 2147483647);
        $options['omit'] ??= [];
        $options['repeat'] = $this->boolean('repeat', true);

        return $options;
    }

    protected function getRedirectUrl(): string
    {
        return route('related.index', ['scenario' => $this->route('scenario')]);
    }
}
