<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Employee;
use DomainException;

final class PayrollCalculation
{
    public const DEDUCTIONS = ['paye', 'pension_employee', 'nhf'];

    public const CONTRIBUTIONS = ['pension_employer', 'nsitf', 'itf'];

    public const STRUCTURE = ['basic_salary_minor', 'housing_minor', 'transport_minor', 'allowance_minor'];

    public const RULESET = 'NG-PAYE-2026';

    public static function annualTax(int $chargeable): int
    {
        if ($chargeable < 0 || $chargeable > Money::MAX_MINOR) {
            throw new DomainException('Use a supported nonnegative annual taxable amount.');
        }
        $annual = 0;
        // Nigeria Tax Act 2025, Fourth Schedule. Widths are in kobo and rates in basis points.
        foreach ([[80000000, 0], [220000000, 1500], [900000000, 1800], [1300000000, 2100], [2500000000, 2300],
            [Money::MAX_MINOR, 2500]] as [$width, $rate]) {
            $portion = min($chargeable, $width);
            $annual += Money::proportion($portion, $rate, 10000);
            $chargeable -= $portion;
            if ($chargeable === 0) {
                break;
            }
        }

        return $annual;
    }

    public function line(Employee $employee, array $input, string $month, int $recordedYtd, array $rates): array
    {
        $identity = ['employee_no' => $employee->employee_no, 'name' => $employee->name];
        $structure = $employee->only(self::STRUCTURE);
        $method = $input['method'];
        $details = ['method' => $method, 'employee' => $identity, 'structure' => $structure];
        if ($method === 'calculated') {
            if (! str_starts_with($month, '2026-')) {
                throw new DomainException('The 2026 PAYE estimate applies only to the 2026 assessment year. Record externally assessed figures for other years.');
            }
            $extra = $this->requiredAmount($input, 'extra_earnings', 'extra cash earnings');
            $gross = SupportedMinor::sum([...array_values($structure), $extra]);
            $annual = $this->requiredAmount($input, 'annual_chargeable', 'reviewed annual chargeable income');
            $outside = $this->requiredAmount($input, 'outside_paye', 'prior PAYE outside this register');
            $paid = SupportedMinor::sum([$recordedYtd, $outside]);
            $annualTax = self::annualTax($annual);
            if ($paid > $annualTax) {
                throw new DomainException('Prior PAYE already exceeds the estimate. Review the reconciliation and record assessed figures.');
            }
            $remainingMonths = 13 - (int) substr($month, 5, 2);
            $bases = [];
            foreach (['pension', 'nhf', 'nsitf', 'itf'] as $key) {
                $bases[$key] = $this->requiredAmount($input, $key.'_basis', strtoupper($key).' basis');
                if ($bases[$key] > $gross) {
                    throw new DomainException('The approved contribution basis cannot exceed the employee’s recorded gross pay.');
                }
                if ($key !== 'pension' && $bases[$key] > 0 && ($rates[$key] ?? 0) === 0) {
                    throw new DomainException('Record an approved contribution rate for each nonzero contribution basis.');
                }
            }
            $amounts = ['paye' => Money::proportion($annualTax - $paid, 1, $remainingMonths),
                'pension_employee' => Money::proportion($bases['pension'], 800, 10000),
                'pension_employer' => Money::proportion($bases['pension'], 1000, 10000)];
            foreach (['nhf', 'nsitf', 'itf'] as $key) {
                $amounts[$key] = Money::proportion($bases[$key], $rates[$key] ?? 0, 10000);
            }
            $details += ['ruleset' => self::RULESET, 'annual_chargeable_minor' => $annual, 'annual_tax_minor' => $annualTax,
                'prior_registered_paye_minor' => $recordedYtd, 'outside_paye_minor' => $outside,
                'remaining_months' => $remainingMonths, 'extra_earnings_minor' => $extra, 'bases' => $bases];
        } else {
            $gross = $this->requiredAmount($input, 'gross', 'assessed gross pay');
            $amounts = [];
            foreach ([...self::DEDUCTIONS, ...self::CONTRIBUTIONS] as $key) {
                $amounts[$key] = $this->requiredAmount($input, $key, str_replace('_', ' ', $key));
            }
        }
        $deductions = SupportedMinor::sum(array_intersect_key($amounts, array_flip(self::DEDUCTIONS)));
        if ($gross <= 0 || $deductions > $gross) {
            throw new DomainException('Gross pay must be positive and cover employee deductions.');
        }

        return ['employee_id' => $employee->id, 'employee_user_id' => $employee->user_id, 'gross_minor' => $gross,
            'deductions_minor' => $deductions, 'net_minor' => $gross - $deductions, 'breakdown' => $details + ['amounts' => $amounts]];
    }

    private function requiredAmount(array $input, string $key, string $label): int
    {
        if (! isset($input[$key])) {
            throw new DomainException('Enter '.$label.' for every selected employee. Enter zero when it does not apply.');
        }

        $amount = Money::fromDecimal($input[$key]);
        if ($amount < 0) {
            throw new DomainException('Payroll input amounts must be nonnegative.');
        }

        return $amount;
    }
}
