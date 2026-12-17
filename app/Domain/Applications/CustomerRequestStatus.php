<?php

namespace App\Domain\Applications;

use App\Domain\Installments\InstallmentCalculationException;
use App\Domain\Installments\InstallmentCalculator;
use App\Models\Application;
use App\Models\Customer;
use App\Models\InstallmentRequest;
use App\Models\WhatsappConversation;

/**
 * What a customer may hear about his own submitted request when he asks
 * "طلبي وصل لفين؟" (owner 2026-10-04): its number, the bike, its price, what
 * he pays, and where it stands in plain words. Nothing of the review itself
 * - no staff names, notes, checks or who changed what.
 */
class CustomerRequestStatus
{
    private const STATUS = [
        // what the agent says for each status: the instructions (§٨)
        'new_request' => ['وصل وفي انتظار المراجعة', null],
        'new' => ['وصل وفي انتظار المراجعة', null],
        'transferred' => ['تحت المراجعة', null],
        'pending' => ['تحت الاستعلام', null],
        'work_check' => ['تحت الاستعلام عن الشغل', null],
        // Owner 2026-12-11: he never hears his request is stopped
        'paused' => ['تحت المراجعة', null],
        'paused_aman' => ['تحت المراجعة', null],
        'edited' => ['تحت المراجعة', null],
        'approved' => ['اتوافق عليه', null],
        'rejected' => ['اترفض', null],
        // Owner 2026-12-17: «تيكت» = rejected, he has a rejected request before
        'ticket' => ['اترفض', null],
        'not_found' => ['اترفض', null],
        'credit_rejected' => ['اترفض', null],
        'iscore_rejected' => ['اترفض', null],
        'criminal_rejected' => ['اترفض', null],
        'delivered' => ['استلم المكنة', null],
        'canceled' => ['اتلغى', null],
        'delivered_elsewhere' => ['اتقفل', null],
    ];

    public function __construct(private readonly InstallmentCalculator $calculator)
    {
    }

    /** @return array<int, array<string, mixed>> newest first, at most 3 */
    public function for(?Customer $customer, WhatsappConversation $conversation): array
    {
        $requests = app(RequestIdentity::class)->query($customer, $conversation)
            ->with(['machine', 'application.installmentPlan.installmentSystem', 'application.machine'])
            ->latest('id')
            ->limit(3)
            ->get();

        return $requests->map(fn (InstallmentRequest $r) => $this->describe($r))->all();
    }

    private function describe(InstallmentRequest $request): array
    {
        // Owner 2026-11-26: the bot's own «متوقف» is our check, not something he is missing.
        $status = $request->isBotIntakeHold() ? 'new_request' : (string) $request->status;
        [$label] = self::STATUS[$status] ?? ['تحت المراجعة', null];
        $reason = $this->reason($request->checks_report);

        $row = [
            'request_number' => $request->id,
            'status' => $label,
            'motorcycle' => trim((string) $request->machine?->name) ?: null,
            'installment_price' => $request->machine_installment_price !== null ? (float) $request->machine_installment_price : null,
            'down_payment' => $request->deposit !== null ? (float) $request->deposit : null,
            'months' => $request->months,
        ] + $this->monthly($request);

        if (in_array($status, InstallmentRequest::REJECTED_STATUSES, true)) {
            $row['refusal'] = StaffDecisionService::isCreditRejection($reason) ? 'credit_record_final' : 'finance_company';
            $row['refusal_reason'] = StaffDecisionService::isCreditRejection($reason) ? null : $reason;
        }

        return array_filter($row, fn ($v) => $v !== null);
    }

    /** @return array{monthly_installment?: float} */
    private function monthly(InstallmentRequest $request): array
    {
        $application = $request->application;
        $plan = $application?->installmentPlan;

        if (! $application?->machine || ! $plan?->installmentSystem) {
            return [];
        }

        try {
            $result = $this->calculator->calculate($application->machine, $plan->installmentSystem, $plan, (float) ($application->down_payment ?? 0), $application->customer_type_id ? (int) $application->customer_type_id : null);
        } catch (InstallmentCalculationException) {
            return [];
        }

        return ['monthly_installment' => (float) $result->monthlyInstallment];
    }

    private function reason(mixed $checksReport): ?string
    {
        $text = is_array($checksReport)
            ? implode("\n", array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $checksReport)))
            : (string) $checksReport;

        return trim($text) === '' ? null : trim($text);
    }
}
