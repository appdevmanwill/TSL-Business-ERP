<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Server-paginated search never loads presentation image snapshots or ledger metadata. */
class DocumentSearchService
{
    public function __construct(private DocumentStatusService $statuses) {}

    public function filters(array $input, string $type): array
    {
        $validated = Validator::make($input, [
            'q' => 'nullable|string|max:120', 'number' => 'nullable|string|max:100', 'customer' => 'nullable|string|max:120',
            'title' => 'nullable|string|max:100', 'reference' => 'nullable|string|max:100',
            'issue_from' => 'nullable|date_format:Y-m-d', 'issue_to' => 'nullable|date_format:Y-m-d',
            'due_from' => 'nullable|date_format:Y-m-d', 'due_to' => 'nullable|date_format:Y-m-d',
            'document_type' => ['nullable', Rule::in(['all', ...array_keys(DocumentPresentationService::TITLES)])],
            'status' => ['nullable', Rule::in(array_keys(DocumentStatusService::OPTIONS))],
            'currency' => ['nullable', Rule::in(DocumentSettingsService::CURRENCIES)],
            'total_min' => ['nullable', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'total_max' => ['nullable', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
        ])->validate();
        $filters = array_replace(array_fill_keys(['q', 'number', 'customer', 'title', 'reference', 'issue_from', 'issue_to',
            'due_from', 'due_to', 'status', 'currency', 'total_min', 'total_max'], ''), ['document_type' => $type],
            array_filter($validated, fn ($value) => $value !== null && $value !== ''));
        foreach (['issue', 'due'] as $prefix) {
            if ($filters[$prefix.'_from'] !== '' && $filters[$prefix.'_to'] !== '' && $filters[$prefix.'_from'] > $filters[$prefix.'_to']) {
                throw ValidationException::withMessages([$prefix.'_to' => 'The end date must be on or after the start date.']);
            }
        }
        if ($filters['total_min'] !== '' && $filters['total_max'] !== '' && Money::fromDecimal($filters['total_max']) < Money::fromDecimal($filters['total_min'])) {
            throw ValidationException::withMessages(['total_max' => 'Maximum amount must be at least the minimum amount.']);
        }

        return $filters;
    }

    public function search(Company $company, string $type, array $input): array
    {
        $filters = $this->filters($input, $type);
        $today = $company->localNow()->toDateString();
        $query = BusinessDocument::query()->select(['business_documents.id', 'business_documents.company_id', 'business_documents.type',
            'business_documents.number', 'business_documents.status', 'business_documents.contact_id', 'business_documents.customer_snapshot',
            'business_documents.presentation', 'business_documents.issue_date', 'business_documents.due_date', 'business_documents.currency',
            'business_documents.total_minor', 'business_documents.balance_minor', 'business_documents.reference'])
            ->where('business_documents.company_id', $company->id)
            ->with(['contact' => fn ($q) => $q->where('company_id', $company->id)->select(['id', 'name', 'email'])]);
        $this->statuses->withFacts($query, $company->id);
        if ($filters['document_type'] !== 'all') {
            $query->where('business_documents.type', $filters['document_type']);
        }
        foreach (['number', 'reference'] as $field) {
            if ($filters[$field] !== '') {
                $this->like($query, 'business_documents.'.$field, $filters[$field]);
            }
        }
        if ($filters['customer'] !== '') {
            $query->where(fn ($q) => $this->customer($q, $company->id, $filters['customer']));
        }
        if ($filters['title'] !== '') {
            $query->where(fn ($q) => $this->title($q, $filters['title']));
        }
        if ($filters['q'] !== '') {
            $query->where(function ($q) use ($company, $filters) {
                $this->like($q, 'business_documents.number', $filters['q']);
                $q->orWhere(fn ($q) => $this->like($q, 'business_documents.reference', $filters['q']))
                    ->orWhere(fn ($q) => $this->customer($q, $company->id, $filters['q']))
                    ->orWhere(fn ($q) => $this->title($q, $filters['q']));
            });
        }
        foreach (['issue' => 'issue_date', 'due' => 'due_date'] as $prefix => $column) {
            if ($filters[$prefix.'_from'] !== '') {
                $query->where('business_documents.'.$column, '>=', $filters[$prefix.'_from']);
            }
            if ($filters[$prefix.'_to'] !== '') {
                $query->where('business_documents.'.$column, '<=', $filters[$prefix.'_to']);
            }
        }
        if ($filters['status'] !== '') {
            $this->statuses->filter($query, $filters['status'], $company->id, $today);
        }
        if ($filters['currency'] !== '') {
            $query->where('business_documents.currency', $filters['currency']);
        }
        if ($filters['total_min'] !== '') {
            $query->where('business_documents.total_minor', '>=', Money::fromDecimal($filters['total_min']));
        }
        if ($filters['total_max'] !== '') {
            $query->where('business_documents.total_minor', '<=', Money::fromDecimal($filters['total_max']));
        }
        $documents = $query->orderByDesc('business_documents.issue_date')->orderByDesc('business_documents.id')->paginate(30)->withQueryString();
        $documents->through(function ($document) use ($today) {
            $title = $document->presentation['layout']['title'] ?? DocumentPresentationService::TITLES[$document->type];
            $status = $this->statuses->describe($document, $today);
            $result = $document->only(['id', 'type', 'number', 'status', 'contact_id', 'issue_date', 'due_date', 'currency', 'total_minor', 'balance_minor', 'reference']);
            $result['issue_date'] = $document->issue_date->toDateString();
            $result['due_date'] = $document->due_date?->toDateString();
            // Existing contact details are only a fallback when the document has no customer snapshot.
            $result['customer_snapshot'] = array_intersect_key($document->customer_snapshot ?? [], array_flip(['name', 'email', 'contact_person']));
            $result['contact'] = $document->contact?->only(['id', 'name', 'email']);

            return $result + ['title' => $title ?: DocumentPresentationService::TITLES[$document->type], 'display_status' => $status,
                'converted_invoice_id' => $document->converted_invoice_id ? (int) $document->converted_invoice_id : null];
        });

        return ['type' => $type, 'documents' => $documents, 'filters' => $filters,
            'statusOptions' => DocumentStatusService::OPTIONS, 'typeOptions' => DocumentPresentationService::TITLES,
            'currencyOptions' => BusinessDocument::where('company_id', $company->id)->distinct()->orderBy('currency')->pluck('currency'), 'today' => $today];
    }

    private function like(Builder $query, string $column, string $term): Builder
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($term)));

        return $query->whereRaw('LOWER('.$wrapped.") LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
    }

    private function customer(Builder $query, int $companyId, string $term): void
    {
        $this->like($query, 'business_documents.customer_snapshot->name', $term);
        foreach (['email', 'contact_person', 'address', 'phone', 'tax_id'] as $field) {
            $query->orWhere(fn ($q) => $this->like($q, 'business_documents.customer_snapshot->'.$field, $term));
        }
        $query->orWhereHas('contact', function ($q) use ($companyId, $term) {
            $q->where('company_id', $companyId)->where(function ($q) use ($term) {
                $this->like($q, 'contacts.name', $term);
                $q->orWhere(fn ($q) => $this->like($q, 'contacts.email', $term));
            });
        });
    }

    private function title(Builder $query, string $term): void
    {
        $this->like($query, 'business_documents.presentation->layout->title', $term);
        $matching = array_keys(array_filter(DocumentPresentationService::TITLES, fn ($title) => str_contains(mb_strtolower($title), mb_strtolower(trim($term)))));
        if ($matching) {
            $query->orWhere(function ($q) use ($matching) {
                $q->whereIn('business_documents.type', $matching)->where(function ($q) {
                    $q->whereNull('business_documents.presentation->layout->title')->orWhere('business_documents.presentation->layout->title', '');
                });
            });
        }
    }
}
