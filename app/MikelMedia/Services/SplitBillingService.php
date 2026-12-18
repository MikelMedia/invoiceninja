<?php

namespace App\MikelMedia\Services;

use App\Factory\InvoiceFactory;
use App\Factory\InvoiceItemFactory;
use App\MikelMedia\Models\SplitBill;
use App\MikelMedia\Models\SplitBillAllocation;
use App\Models\Invoice;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SplitBillingService
{
    /**
     * Split a master invoice across multiple client payers by percentage or fixed amount,
     * optionally generating child invoices immediately.
     *
     * @param array<int, array{client_id:int, percentage?:float, amount?:float}> $allocations
     */
    public function createSplitBill(
        Invoice $sourceInvoice,
        int $userId,
        string $splitMode,
        array $allocations,
        ?string $title = null,
        bool $generateInvoices = true
    ): SplitBill {
        if (count($allocations) < 2) {
            throw new DomainException('Split billing requires at least 2 payer allocations.');
        }

        $total = round((float) $sourceInvoice->amount, 2);
        if ($total <= 0) {
            throw new DomainException('Source invoice amount must be greater than zero.');
        }

        $normalized = $this->validateAndNormalizeAllocations($splitMode, $allocations, $total);

        return DB::transaction(function () use ($sourceInvoice, $userId, $splitMode, $normalized, $total, $title, $generateInvoices) {
            $splitBill = SplitBill::create([
                'company_id' => $sourceInvoice->company_id,
                'source_invoice_id' => $sourceInvoice->id,
                'title' => $title ?: ('Split Billing — ' . ($sourceInvoice->number ?: 'Factura #' . $sourceInvoice->id)),
                'total_amount' => $total,
                'split_mode' => $splitMode,
                'status' => SplitBill::STATUS_DRAFT,
            ]);

            foreach ($normalized as $row) {
                SplitBillAllocation::create([
                    'split_bill_id' => $splitBill->id,
                    'client_id' => $row['client_id'],
                    'percentage' => $row['percentage'],
                    'amount' => $row['amount'],
                    'status' => SplitBillAllocation::STATUS_PENDING,
                ]);
            }

            $splitBill->load('allocations.client');

            if ($generateInvoices) {
                return $this->generateChildInvoices($splitBill, $sourceInvoice, $userId);
            }

            return $splitBill;
        });
    }

    public function generateChildInvoices(SplitBill $splitBill, Invoice $sourceInvoice, int $userId): SplitBill
    {
        $splitBill->load('allocations');

        foreach ($splitBill->allocations as $index => $alloc) {
            if ($alloc->child_invoice_id) {
                continue;
            }

            $child = InvoiceFactory::create($splitBill->company_id, $userId);
            $child->client_id = $alloc->client_id;
            $child->number = ($sourceInvoice->number ?: 'INV-' . $sourceInvoice->id) . '-S' . ($index + 1);
            $child->date = now()->format('Y-m-d');
            $child->due_date = $sourceInvoice->due_date ?: now()->addDays(15)->format('Y-m-d');
            $child->public_notes = sprintf(
                'Factura dividida (%s%% de %s) — %s',
                number_format((float) $alloc->percentage, 2),
                $sourceInvoice->number ?: ('#' . $sourceInvoice->id),
                $splitBill->title
            );
            $child->private_notes = "[SPLIT_BILL_ID:{$splitBill->id}] Parent Invoice #{$sourceInvoice->id}";

            $item = InvoiceItemFactory::create();
            $item->product_key = 'SPLIT-' . strtoupper(Str::random(4));
            $item->notes = sprintf(
                '%s — Participación del %s%%',
                $splitBill->title,
                number_format((float) $alloc->percentage, 2)
            );
            $item->quantity = 1;
            $item->cost = $alloc->amount;
            $item->net_cost = $alloc->amount;
            $item->line_total = $alloc->amount;
            $item->gross_line_total = $alloc->amount;
            $item->type_id = '2';

            $child->line_items = [$item];
            $child->amount = $alloc->amount;
            $child->balance = $alloc->amount;
            $child->save();

            $alloc->child_invoice_id = $child->id;
            $alloc->status = SplitBillAllocation::STATUS_INVOICED;
            $alloc->save();
        }

        $splitBill->status = SplitBill::STATUS_ACTIVE;
        $splitBill->save();

        return $splitBill->fresh('allocations.client', 'allocations.childInvoice');
    }

    public function computeSummary(SplitBill $splitBill): array
    {
        $splitBill->loadMissing('allocations.childInvoice');
        $collected = 0.0;

        foreach ($splitBill->allocations as $alloc) {
            $paid = $alloc->childInvoice ? (float) $alloc->childInvoice->paid_to_date : 0.0;
            $collected += $paid;
            if ($alloc->childInvoice && $alloc->childInvoice->balance <= 0 && $alloc->amount > 0 && $alloc->status !== SplitBillAllocation::STATUS_PAID) {
                $alloc->status = SplitBillAllocation::STATUS_PAID;
                $alloc->save();
            }
        }

        $progress = $splitBill->total_amount > 0 ? min(100, round(($collected / $splitBill->total_amount) * 100, 1)) : 0;

        return [
            'total_amount' => $splitBill->total_amount,
            'collected_amount' => round($collected, 2),
            'remaining_amount' => round(max(0, $splitBill->total_amount - $collected), 2),
            'progress_percent' => $progress,
        ];
    }

    private function validateAndNormalizeAllocations(string $splitMode, array $allocations, float $total): array
    {
        $normalized = [];

        if ($splitMode === 'percentage') {
            $pctSum = round(collect($allocations)->sum(fn ($a) => (float) ($a['percentage'] ?? 0)), 2);
            if (abs($pctSum - 100.0) > 0.05) {
                throw new DomainException("Split percentages must sum to 100% (received {$pctSum}%).");
            }

            $allocated = 0.0;
            $last = count($allocations) - 1;
            foreach (array_values($allocations) as $i => $row) {
                $pct = (float) $row['percentage'];
                $amt = $i === $last ? round($total - $allocated, 2) : round($total * ($pct / 100), 2);
                $allocated = round($allocated + $amt, 2);

                $normalized[] = [
                    'client_id' => (int) $row['client_id'],
                    'percentage' => round($pct, 4),
                    'amount' => $amt,
                ];
            }

            return $normalized;
        }

        if ($splitMode === 'fixed') {
            $amtSum = round(collect($allocations)->sum(fn ($a) => (float) ($a['amount'] ?? 0)), 2);
            if (abs($amtSum - $total) > 0.02) {
                throw new DomainException("Fixed split amounts (\${$amtSum}) must equal total invoice amount (\${$total}).");
            }

            foreach ($allocations as $row) {
                $amt = round((float) $row['amount'], 2);
                $normalized[] = [
                    'client_id' => (int) $row['client_id'],
                    'percentage' => round(($amt / $total) * 100, 4),
                    'amount' => $amt,
                ];
            }

            return $normalized;
        }

        throw new DomainException("Invalid split_mode '{$splitMode}'. Use 'percentage' or 'fixed'.");
    }
}
