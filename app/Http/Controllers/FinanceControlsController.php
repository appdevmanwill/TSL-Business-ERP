<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\TaxCode;
use App\Services\ClassificationDefaults;
use App\Services\CompanyContext;
use App\Services\FinanceReviewSettings;
use App\Services\TaxCodeService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class FinanceControlsController extends Controller
{
    public function index(Request $r, CompanyContext $context, ClassificationDefaults $defaults, FinanceReviewSettings $settings)
    {
        $c = $context->current($r);
        $canManage = $settings->canManage($c, $r->user());

        return Inertia::render('Admin/FinanceControls', ['accounts' => Account::where('company_id', $c->id)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'type', 'subtype']), 'taxCodes' => TaxCode::where('company_id', $c->id)->orderBy('code')->get(), 'defaults' => $defaults->values($c->id),
            'documentApproval' => ['enabled' => $settings->enabled($c->id, FinanceReviewSettings::DOCUMENTS), 'can_manage' => $canManage],
            'transactionReview' => ['enabled' => $settings->enabled($c->id, FinanceReviewSettings::QUICK_TRANSACTIONS), 'can_manage' => $canManage],
            'accountingActionReview' => ['enabled' => $settings->enabled($c->id, FinanceReviewSettings::ACCOUNTING_ACTIONS), 'can_manage' => $canManage],
            'paymentReview' => ['enabled' => $settings->enabled($c->id, FinanceReviewSettings::PAYMENTS), 'can_manage' => $canManage]]);
    }

    public function taxCode(Request $r, CompanyContext $context, TaxCodeService $service, ?TaxCode $code = null)
    {
        $service->save($context->current($r), $r->user(), $r->all(), $code);

        return back()->with('success', 'TaxCode version saved. Historical posted amounts and document tax snapshots are unchanged.');
    }

    public function defaults(Request $r, CompanyContext $context, ClassificationDefaults $service)
    {
        $service->save($context->current($r), $r->user(), $r->all());

        return back()->with('success', 'Defaults saved for new work only. Existing draft line selections and posted classifications are unchanged.');
    }

    public function documentApproval(Request $r, CompanyContext $context, FinanceReviewSettings $settings)
    {
        $data = $r->validate(['enabled' => 'required|boolean', 'confirmed' => 'required|accepted']);
        $settings->configure($context->current($r), $r->user(), FinanceReviewSettings::DOCUMENTS, (bool) $data['enabled']);

        return back()->with('success', 'Document approval policy saved.');
    }

    public function transactionReview(Request $r, CompanyContext $context, FinanceReviewSettings $settings)
    {
        $data = $r->validate(['enabled' => 'required|boolean', 'confirmed' => 'required|accepted']);
        $settings->configure($context->current($r), $r->user(), FinanceReviewSettings::QUICK_TRANSACTIONS, (bool) $data['enabled']);

        return back()->with('success', 'Quick transaction review policy saved.');
    }

    public function accountingActionReview(Request $r, CompanyContext $context, FinanceReviewSettings $settings)
    {
        $data = $r->validate(['enabled' => 'required|boolean', 'confirmed' => 'required|accepted']);
        $settings->configure($context->current($r), $r->user(), FinanceReviewSettings::ACCOUNTING_ACTIONS, (bool) $data['enabled']);

        return back()->with('success', 'Accounting action review policy saved.');
    }

    public function paymentReview(Request $r, CompanyContext $context, FinanceReviewSettings $settings)
    {
        $data = $r->validate(['enabled' => 'required|boolean', 'confirmed' => 'required|accepted']);
        $settings->configure($context->current($r), $r->user(), FinanceReviewSettings::PAYMENTS, (bool) $data['enabled']);

        return back()->with('success', 'Payment review policy saved.');
    }
}
