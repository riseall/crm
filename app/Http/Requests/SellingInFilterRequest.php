<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class SellingInFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'pilar'   => $this->normalizePilarInput(),
            'product' => $this->normalizeArrayInput('product'),
            'pm'      => $this->normalizeArrayInput('pm'),
        ]);
    }

    public function rules(): array
    {
        return [
            'bulan'        => ['nullable', 'integer', 'between:1,12'],
            'tahun'        => ['nullable', 'integer', 'min:2000'],
            'start_date'   => ['nullable', 'date_format:Y-m-d', 'required_with:end_date'],
            'end_date'     => ['nullable', 'date_format:Y-m-d', 'required_with:start_date', 'after_or_equal:start_date'],
            'pilar'        => ['nullable', 'array'],
            'pilar.*'      => ['string', 'distinct', 'in:ETHIPROM,ETHICOM,ETHICAL,OGB,OTC,ALKES,TOLL IN,EXPORT'],
            'product'      => ['nullable', 'array'],
            'product.*'    => ['string', 'distinct', 'max:50'],
            'pm'           => ['nullable', 'array'],
            'pm.*'         => ['string', 'distinct', 'max:20'],
            'search'       => ['nullable'],
            'search.value' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function bulan(): int
    {
        if ($this->filled('start_date')) {
            return Carbon::parse($this->input('start_date'))->month;
        }

        return (int) $this->get('bulan', now()->month);
    }

    public function tahun(): int
    {
        if ($this->filled('start_date')) {
            return Carbon::parse($this->input('start_date'))->year;
        }

        return (int) $this->get('tahun', now()->year);
    }

    public function startDate(): string
    {
        if ($this->filled('start_date')) {
            return Carbon::parse($this->input('start_date'))->toDateString();
        }

        return Carbon::create($this->tahun(), $this->bulan(), 1)->startOfMonth()->toDateString();
    }

    public function endDate(): string
    {
        if ($this->filled('end_date')) {
            return Carbon::parse($this->input('end_date'))->toDateString();
        }

        return Carbon::create($this->tahun(), $this->bulan(), 1)->endOfMonth()->toDateString();
    }

    /**
     * Potong akhir periode pada hari ini bila rentang mencakup bulan berjalan agar perbandingan apple-to-apple.
     */
    public function effectiveEndDate(): string
    {
        $start = Carbon::parse($this->startDate())->startOfDay();
        $end = Carbon::parse($this->endDate())->startOfDay();
        $today = Carbon::today();

        if ($start->lte($today) && $end->gt($today)) {
            return $today->toDateString();
        }

        return $end->toDateString();
    }

    public function prevStartDate(): string
    {
        return $this->effectivePrevDateRange()[0];
    }

    public function prevEndDate(): string
    {
        return $this->effectivePrevDateRange()[1];
    }

    public function effectivePrevDateRange(): array
    {
        $start = Carbon::parse($this->startDate())->startOfDay();
        $end = Carbon::parse($this->effectiveEndDate())->startOfDay();
        $days = $start->diffInDays($end) + 1;

        return [
            $start->copy()->subDays($days)->toDateString(),
            $start->copy()->subDay()->toDateString(),
        ];
    }

    private function normalizeArrayInput(string $key): ?array
    {
        $value = $this->input($key);

        if ($value === null || $value === '') {
            return null;
        }

        return collect(is_array($value) ? $value : [$value])
            ->filter(fn($item) => $item !== null && $item !== '')
            ->map(fn($item) => (string) $item)
            ->unique()
            ->sort()
            ->values()
            ->all() ?: null;
    }

    private function normalizePilarInput(): ?array
    {
        $pilars = $this->normalizeArrayInput('pilar');

        if ($pilars === null) {
            return null;
        }

        return collect($pilars)
            ->flatMap(function (string $pilar): array {
                $upper = strtoupper($pilar);
                if ($upper === 'GENERIK') {
                    return ['OGB'];
                }
                if ($upper === 'ETHICAL') {
                    return ['ETHICOM', 'ETHIPROM'];
                }

                return [$upper];
            })
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
