<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Finite activity projection: never expose raw audit payloads, IPs, credentials or hidden-module targets. */
class CompanyActivity
{
    public function page(Company $c, User $actor, int $page = 1): array
    {
        $allowed = [];
        foreach (['document' => 'documents.view', 'transaction' => 'transactions.view', 'project' => 'projects.view', 'asset' => 'assets.view', 'payment' => 'payments.view'] as $prefix => $permission) {
            if ($actor->hasPermission($c->id, $permission)) {
                $allowed[] = $prefix;
            }
        }
        $q = DB::table('audit_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.company_id', $c->id)->where(function ($query) use ($allowed) {
            if (! $allowed) {
                $query->whereRaw('1=0');
            }foreach ($allowed as $prefix) {
                $query->orWhere('e.event', 'like', $prefix.'.%');
            }
        });

        return $q->latest('e.id')->paginate(25, ['e.id', 'e.event', 'e.auditable_type', 'e.auditable_id', 'e.created_at', 'u.name as actor'], 'activity_page', max(1, $page))->through(function ($row) use ($c) {
            $url = null;
            $label = null;
            if ($row->auditable_type === BusinessDocument::class) {
                $target = BusinessDocument::where('company_id', $c->id)->find($row->auditable_id);
                if ($target) {
                    $url = '/documents/view/'.$target->id;
                    $label = $target->number;
                }
            }
            if ($row->auditable_type === QuickTransaction::class) {
                $target = QuickTransaction::where('company_id', $c->id)->find($row->auditable_id);
                if ($target) {
                    $url = '/transactions/'.$target->id;
                    $label = $target->transaction_no;
                }
            }
            if ($row->auditable_type === Project::class) {
                $target = Project::where('company_id', $c->id)->find($row->auditable_id);
                if ($target) {
                    $url = '/projects/'.$target->id;
                    $label = $target->code;
                }
            }

            return ['id' => $row->id, 'event' => str_replace(['.', '_'], ' ', $row->event), 'actor' => $row->actor ?? 'Historical/system actor', 'at' => $row->created_at, 'label' => $label, 'url' => $url];
        })->toArray();
    }
}
