<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProjectProfitability
{
    private const ZERO = ['revenue_minor' => 0, 'cost_minor' => 0];

    public function __construct(private ProjectService $projects) {}

    public function report(int $company, string $from, string $to): array
    {
        $ledger = $withoutProject = $withoutClient = self::ZERO;
        $projects = $clients = [];
        foreach ($this->postedGroups($company, $from, $to)->get() as $row) {
            $amounts = [
                'revenue_minor' => SupportedMinor::difference($row->revenue_credit, $row->revenue_debit),
                'cost_minor' => SupportedMinor::difference($row->cost_debit, $row->cost_credit),
            ];
            $ledger = $this->add($ledger, $amounts);
            $clientId = $row->direct_client_id;
            $clientName = $row->direct_client_name;
            if ($row->project_id !== null) {
                $clientId = $row->client_conflict ? null : $row->project_client_id;
                $clientName = $clientId ? $row->project_client_name : null;
                $projects[] = $this->withMargin($amounts) + [
                    'id' => $row->project_id, 'code' => $row->project_code, 'name' => $row->project_name,
                    'client' => $clientName, 'client_conflict' => (bool) $row->client_conflict,
                ];
            } else {
                $withoutProject = $this->add($withoutProject, $amounts);
            }
            if ($clientId === null) {
                $withoutClient = $this->add($withoutClient, $amounts);
            } else {
                $clients[$clientId] ??= self::ZERO + ['id' => $clientId, 'name' => $clientName, 'project_count' => 0];
                $clients[$clientId] = $this->add($clients[$clientId], $amounts);
                $clients[$clientId]['project_count'] += (int) ($row->project_id !== null);
            }
        }
        $clients = array_values(array_map($this->withMargin(...), $clients));
        $order = fn (array $left, array $right) => [$left['profit_minor'], $left['name'], $left['id']]
            <=> [$right['profit_minor'], $right['name'], $right['id']];
        usort($projects, $order);
        usort($clients, $order);

        return [
            'summaries' => array_map($this->withMargin(...), [
                'ledger' => $ledger,
                'unassigned_project' => $withoutProject,
                'unassigned_client' => $withoutClient,
            ]),
            'projects' => $projects, 'clients' => $clients,
        ];
    }

    private function postedGroups(int $company, string $from, string $to): Builder
    {
        $sources = DB::query()->fromSub($this->projects->journalAttributions($company, $from, $to), 'source_links')
            ->groupBy('journal_id')->selectRaw('journal_id, MIN(project_id) as project_id, MIN(customer_id) as customer_id,
                COUNT(DISTINCT project_id) as project_count, COUNT(DISTINCT customer_id) as customer_count');
        $labour = LabourAllocations::projectCostLinks($company)->whereBetween('entry.entry_date', [$from, $to])
            ->select('cost.journal_line_id', 'cost.project_id');
        $assignedProject = DB::raw('CASE WHEN order_scope.id IS NOT NULL THEN order_scope.project_id
            WHEN source.project_count > 1
            OR (source.project_id IS NOT NULL AND labour.project_id IS NOT NULL AND source.project_id <> labour.project_id)
            THEN NULL ELSE COALESCE(labour.project_id, source.project_id) END');

        return DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('journal.company_id', $company)->where('account.company_id', $company)
            ->where('journal.status', 'posted')->whereBetween('journal.entry_date', [$from, $to])
            ->whereIn('account.type', ['income', 'other_income', 'expense', 'cost_of_sales'])
            ->leftJoinSub($sources, 'source', 'source.journal_id', '=', 'journal.id')
            ->leftJoinSub($labour, 'labour', 'labour.journal_line_id', '=', 'line.id')
            ->leftJoin('purchase_bill_match_orders as order_scope', fn ($join) => $join
                ->on('order_scope.id', '=', 'line.purchase_bill_match_order_id')->where('order_scope.company_id', $company))
            ->leftJoin('projects as project', fn ($join) => $join->on('project.id', '=', $assignedProject)->where('project.company_id', $company))
            ->leftJoin('contacts as client', fn ($join) => $join->on('client.id', '=', 'project.contact_id')
                ->where('client.company_id', $company)->whereIn('client.type', ['customer', 'both']))
            ->leftJoin('contacts as direct', fn ($join) => $join->on('direct.id', '=', 'source.customer_id')
                ->where('direct.company_id', $company)->whereIn('direct.type', ['customer', 'both'])
                ->where('source.customer_count', 1)->whereNull('source.project_id')->whereNull('labour.project_id'))
            ->groupBy('project.id', 'project.code', 'project.name', 'client.id', 'client.name', 'direct.id', 'direct.name')
            ->select('project.id as project_id', 'project.code as project_code', 'project.name as project_name',
                'client.id as project_client_id', 'client.name as project_client_name', 'direct.id as direct_client_id', 'direct.name as direct_client_name')
            ->selectRaw("SUM(CASE WHEN account.type IN ('income', 'other_income') THEN line.credit_minor ELSE 0 END) AS revenue_credit,
                SUM(CASE WHEN account.type IN ('income', 'other_income') THEN line.debit_minor ELSE 0 END) AS revenue_debit,
                SUM(CASE WHEN account.type IN ('expense', 'cost_of_sales') THEN line.debit_minor ELSE 0 END) AS cost_debit,
                SUM(CASE WHEN account.type IN ('expense', 'cost_of_sales') THEN line.credit_minor ELSE 0 END) AS cost_credit,
                MAX(CASE WHEN project.contact_id IS NOT NULL AND source.customer_id IS NOT NULL
                    AND (source.customer_count > 1 OR source.customer_id <> project.contact_id) THEN 1 ELSE 0 END) AS client_conflict");
    }

    private function withMargin(array $amounts): array
    {
        $profit = SupportedMinor::difference($amounts['revenue_minor'], $amounts['cost_minor']);

        return $amounts + ['profit_minor' => $profit,
            'margin_percent' => $amounts['revenue_minor'] > 0 ? round(100 * ($profit / $amounts['revenue_minor']), 1) : null];
    }

    private function add(array $left, array $right): array
    {
        foreach (array_keys(self::ZERO) as $field) {
            $left[$field] = SupportedMinor::sum([$left[$field], $right[$field]]);
        }

        return $left;
    }
}
