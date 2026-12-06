<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Support\ContactTaxProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ContactController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $filters = $request->validate(['type' => 'sometimes|nullable|in:customer,supplier', 'q' => 'sometimes|nullable|string|max:100']);
        $query = Contact::where('company_id', $company->id);
        if (! empty($filters['type'])) {
            $query->whereIn('type', [$filters['type'], 'both']);
        }
        $search = $filters['q'] ?? '';
        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn ($where) => $where->whereRaw("name LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$term])->orWhereRaw("phone LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("tax_id LIKE ? ESCAPE '!'", [$term])->orWhereRaw("registration_number LIKE ? ESCAPE '!'", [$term]));
        }

        return Inertia::render('Contacts/Index', ['contacts' => $query->orderBy('name')->orderBy('id')->paginate(50)->withQueryString()
            ->through(fn (Contact $contact) => $contact->makeVisible(['registration_number', 'entity_type'])),
            'filters' => $filters, 'entityTypes' => ContactTaxProfile::ENTITY_TYPES]);
    }

    public function store(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($request->user()->hasPermission($company->id, 'contacts.manage'), 403);
        $data = $this->validated($request);
        DB::transaction(function () use ($company, $data, $audit, $request) {
            $contactPerson = $data['contact_person'] ?? null;
            unset($data['contact_person']);
            $contact = Contact::create($data + ['company_id' => $company->id, 'metadata' => ['contact_person' => $contactPerson]]);
            $audit->record('contact.created', $contact, [], $this->auditFields($contact), [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Contact created. You can start a quotation, proforma or invoice from the directory.');
    }

    public function update(Request $request, CompanyContext $context, Contact $contact, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($request->user()->hasPermission($company->id, 'contacts.manage'), 403);
        abort_unless($contact->company_id === $company->id, 404);
        $data = $this->validated($request);
        DB::transaction(function () use ($company, $contact, $data, $audit, $request) {
            $record = Contact::where('company_id', $company->id)->whereKey($contact->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditFields($record);
            $metadata = $record->metadata ?? [];
            if (array_key_exists('contact_person', $data)) {
                $metadata['contact_person'] = $data['contact_person'];
            }
            unset($data['contact_person']);
            $record->update($data + ['metadata' => $metadata]);
            // Master edits never rewrite document-level customer/presentation snapshots.
            $audit->record('contact.updated', $record, $before, $this->auditFields($record), [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Contact updated. Saved document snapshots keep their original customer details.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'type' => 'required|in:customer,supplier,both', 'name' => 'required|string|max:255',
            'contact_person' => 'sometimes|nullable|string|max:255', 'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:100', 'address' => 'nullable|string|max:2000', 'tax_id' => 'sometimes|nullable|string|max:100',
            'registration_number' => ['sometimes', 'nullable', 'string', 'max:'.ContactTaxProfile::REGISTRATION_LIMIT, 'regex:'.ContactTaxProfile::REGISTRATION_PATTERN],
            'entity_type' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(ContactTaxProfile::ENTITY_TYPES))],
            'currency' => ['nullable', Rule::in(DocumentSettingsService::CURRENCIES)],
            'payment_terms_days' => 'sometimes|integer|min:0|max:365',
            'company_id' => 'prohibited', 'metadata' => 'prohibited', 'credit_limit_minor' => 'prohibited',
        ]);
    }

    private function auditFields(Contact $contact): array
    {
        return $contact->only(['type', 'name', 'email', 'phone', 'address', 'tax_id', 'registration_number', 'entity_type', 'currency', 'payment_terms_days'])
            + ['contact_person' => $contact->metadata['contact_person'] ?? null];
    }
}
