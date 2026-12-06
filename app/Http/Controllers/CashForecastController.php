<?php

namespace App\Http\Controllers;

use App\Services\CashForecast;
use App\Services\CompanyContext;
use App\Services\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class CashForecastController extends Controller
{
    public function index(Request $request, CompanyContext $context, CashForecast $forecast)
    {
        $company = $context->current($request);
        $start = $company->localNow()->toImmutable()->startOfDay();

        return Inertia::render('Reports/CashForecast', ['forecast' => DB::transaction(fn () => $forecast->projection($company, $start))]);
    }

    public function scenario(Request $request, CompanyContext $context, CashForecast $forecast)
    {
        $company = $context->current($request);
        $start = $company->localNow()->toImmutable()->startOfDay();
        $input = $request->validate(['receipt_delay_days' => 'required|integer|min:0|max:91', 'entries' => 'nullable|array|max:30',
            'entries.*' => 'required|array:on,direction,amount,description',
            'entries.*.on' => 'required|date_format:Y-m-d|after_or_equal:'.$start->toDateString()
                .'|before_or_equal:'.$start->addDays(CashForecast::WEEKS * 7 - 1)->toDateString(),
            'entries.*.direction' => 'required|in:in,out', 'entries.*.description' => 'required|string|max:120',
            'entries.*.amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D']]);
        $entries = array_map(fn (array $item) => ['on' => $item['on'], 'direction' => $item['direction'],
            'amount_minor' => Money::fromDecimal($item['amount'])], $input['entries'] ?? []);

        return response()->json(DB::transaction(fn () => $forecast->projection($company, $start,
            ['receipt_delay_days' => (int) $input['receipt_delay_days'], 'entries' => $entries])));
    }
}
