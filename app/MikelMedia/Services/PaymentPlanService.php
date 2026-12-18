<?php

namespace App\MikelMedia\Services;

use App\MikelMedia\Models\PaymentPlan;
use App\MikelMedia\Models\PaymentPlanInstallment;
use App\Models\Invoice;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

class PaymentPlanService
{
    /**
     * Create a structured payment plan for an invoice (with cent-accurate rounding)
     * and sync the first pending installment into Invoice Ninja's `partial` fields.
     */
    public function createForInvoice(
        Invoice $invoice,
        string $template = '50_50',
        ?string $startDate = null,
        ?array $customInstallments = null,
        ?string $name = null
    ): PaymentPlan {
        $total = round((float) ($invoice->balance > 0 ? $invoice->balance : $invoice->amount), 2);
        if ($total <= 0) {
            throw new DomainException('Invoice amount must be greater than zero to create a payment plan.');
        }

        $start = $startDate ? Carbon::parse($startDate) : now();
        $schedule = $customInstallments && count($customInstallments) > 0
            ? $this->normalizeCustomSchedule($customInstallments, $total)
            : $this->buildTemplateSchedule($template, $total, $start);

        return DB::transaction(function () use ($invoice, $template, $total, $schedule, $name) {
            // Cancel any previous active plan on the same invoice
            PaymentPlan::where('invoice_id', $invoice->id)
                ->where('status', PaymentPlan::STATUS_ACTIVE)
                ->update(['status' => PaymentPlan::STATUS_CANCELLED]);

            $plan = PaymentPlan::create([
                'company_id' => $invoice->company_id,
                'invoice_id' => $invoice->id,
                'name' => $name ?: ("Plan {$template} — Factura " . ($invoice->number ?: '#' . $invoice->id)),
                'template' => $template,
                'total_amount' => $total,
                'installments_count' => count($schedule),
                'status' => PaymentPlan::STATUS_ACTIVE,
            ]);

            foreach ($schedule as $index => $row) {
                PaymentPlanInstallment::create([
                    'payment_plan_id' => $plan->id,
                    'sequence' => $index + 1,
                    'label' => $row['label'],
                    'amount' => $row['amount'],
                    'due_date' => $row['due_date'],
                    'status' => PaymentPlanInstallment::STATUS_PENDING,
                ]);
            }

            $plan->load('installments');
            $this->syncInvoicePartial($plan, $invoice);

            return $plan;
        });
    }

    public function markInstallmentPaid(PaymentPlanInstallment $installment): PaymentPlan
    {
        $installment->status = PaymentPlanInstallment::STATUS_PAID;
        $installment->paid_at = now();
        $installment->save();

        $plan = $installment->plan()->with('installments')->firstOrFail();
        $invoice = Invoice::withoutGlobalScopes()->find($plan->invoice_id);

        if ($plan->nextInstallment() === null) {
            $plan->status = PaymentPlan::STATUS_COMPLETED;
            $plan->save();
            if ($invoice) {
                $invoice->partial = 0;
                $invoice->partial_due_date = null;
                $invoice->save();
            }
        } elseif ($invoice) {
            $this->syncInvoicePartial($plan, $invoice);
        }

        return $plan->fresh('installments');
    }

    /**
     * Reconcile all active plans against actual Invoice Ninja paid_to_date amounts and overdue dates.
     */
    public function syncAllActivePlans(): array
    {
        $updated = 0;
        $overdueMarked = 0;

        $plans = PaymentPlan::with('installments')
            ->where('status', PaymentPlan::STATUS_ACTIVE)
            ->get();

        foreach ($plans as $plan) {
            $invoice = Invoice::withoutGlobalScopes()->find($plan->invoice_id);
            if (!$invoice) {
                continue;
            }

            $paidToDate = (float) $invoice->paid_to_date;
            $cumulative = 0.0;

            foreach ($plan->installments as $inst) {
                $cumulative = round($cumulative + $inst->amount, 2);
                if ($paidToDate + 0.01 >= $cumulative && $inst->status !== PaymentPlanInstallment::STATUS_PAID) {
                    $inst->status = PaymentPlanInstallment::STATUS_PAID;
                    $inst->paid_at = now();
                    $inst->save();
                    $updated++;
                } elseif ($inst->status === PaymentPlanInstallment::STATUS_PENDING && $inst->due_date->isPast()) {
                    $inst->status = PaymentPlanInstallment::STATUS_OVERDUE;
                    $inst->save();
                    $overdueMarked++;
                }
            }

            $plan->refresh()->load('installments');
            if ($plan->nextInstallment() === null) {
                $plan->status = PaymentPlan::STATUS_COMPLETED;
                $plan->save();
            } else {
                $this->syncInvoicePartial($plan, $invoice);
            }
        }

        return ['plans_checked' => $plans->count(), 'installments_reconciled' => $updated, 'overdue_marked' => $overdueMarked];
    }

    private function syncInvoicePartial(PaymentPlan $plan, Invoice $invoice): void
    {
        $next = $plan->nextInstallment();
        if (!$next) {
            return;
        }

        $invoice->partial = $next->amount;
        $invoice->partial_due_date = $next->due_date->format('Y-m-d');
        $invoice->save();
    }

    private function buildTemplateSchedule(string $template, float $total, Carbon $start): array
    {
        $presets = [
            '50_50' => [
                ['pct' => 50, 'days' => 0, 'label' => 'Cuota 1/2 — Inicio (50%)'],
                ['pct' => 50, 'days' => 30, 'label' => 'Cuota 2/2 — Entrega (50%)'],
            ],
            '30_40_30' => [
                ['pct' => 30, 'days' => 0, 'label' => 'Hito 1/3 — Arranque (30%)'],
                ['pct' => 40, 'days' => 15, 'label' => 'Hito 2/3 — Producción (40%)'],
                ['pct' => 30, 'days' => 30, 'label' => 'Hito 3/3 — Entrega Final (30%)'],
            ],
            'monthly_3' => [
                ['pct' => 33.3333, 'days' => 0, 'label' => 'Cuota 1/3 (Mes 1)'],
                ['pct' => 33.3333, 'days' => 30, 'label' => 'Cuota 2/3 (Mes 2)'],
                ['pct' => 33.3334, 'days' => 60, 'label' => 'Cuota 3/3 (Mes 3)'],
            ],
            'monthly_6' => collect(range(1, 6))->map(fn ($i) => [
                'pct' => 100 / 6,
                'days' => ($i - 1) * 30,
                'label' => "Cuota {$i}/6 (Mes {$i})",
            ])->all(),
        ];

        $rows = $presets[$template] ?? $presets['50_50'];
        $schedule = [];
        $allocated = 0.0;
        $lastIdx = count($rows) - 1;

        foreach ($rows as $i => $row) {
            $amount = $i === $lastIdx
                ? round($total - $allocated, 2)
                : round($total * ($row['pct'] / 100), 2);
            $allocated = round($allocated + $amount, 2);

            $schedule[] = [
                'label' => $row['label'],
                'amount' => $amount,
                'due_date' => $start->copy()->addDays($row['days'])->format('Y-m-d'),
            ];
        }

        return $schedule;
    }

    private function normalizeCustomSchedule(array $custom, float $total): array
    {
        $sum = round(collect($custom)->sum(fn ($c) => (float) ($c['amount'] ?? 0)), 2);
        if (abs($sum - $total) > 0.02) {
            throw new DomainException("Custom installment amounts (\${$sum}) must equal invoice total (\${$total}).");
        }

        return collect($custom)->values()->map(fn ($row, $idx) => [
            'label' => (string) ($row['label'] ?? 'Cuota ' . ($idx + 1)),
            'amount' => round((float) $row['amount'], 2),
            'due_date' => Carbon::parse($row['due_date'] ?? now()->addDays($idx * 30))->format('Y-m-d'),
        ])->all();
    }
}
