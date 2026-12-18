<?php

namespace App\MikelMedia\Services;

use App\MikelMedia\Models\Approval;
use App\Models\Invoice;
use App\Models\Quote;
use DomainException;

class ApprovalWorkflowService
{
    public function submitForApproval(
        int $companyId,
        string $type,
        int $entityId,
        array $meta = []
    ): Approval {
        $this->assertValidType($type);

        return Approval::updateOrCreate(
            ['approvable_type' => $type, 'approvable_id' => $entityId],
            [
                'company_id' => $companyId,
                'status' => Approval::STATUS_PENDING,
                'source' => $meta['source'] ?? 'manual',
                'crm_reference' => $meta['crm_reference'] ?? null,
                'meeting_notes' => $meta['meeting_notes'] ?? null,
                'ai_rationale' => $meta['ai_rationale'] ?? null,
                'ai_recommendations' => $meta['ai_recommendations'] ?? null,
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_notes' => null,
            ]
        );
    }

    public function approve(Approval $approval, ?int $reviewerId = null, ?string $notes = null, bool $markSent = false): Approval
    {
        if (!in_array($approval->status, [Approval::STATUS_DRAFT, Approval::STATUS_PENDING, Approval::STATUS_REJECTED], true)) {
            throw new DomainException("Cannot approve record in status '{$approval->status}'.");
        }

        $approval->status = Approval::STATUS_APPROVED;
        $approval->reviewed_by = $reviewerId;
        $approval->reviewed_at = now();
        $approval->review_notes = $notes;
        $approval->save();

        $entity = $approval->resolveEntity();
        if ($entity) {
            $tag = '[APPROVED ' . now()->format('Y-m-d H:i') . ']';
            $entity->private_notes = trim(($entity->private_notes ?? '') . "\n{$tag}" . ($notes ? " {$notes}" : ''));
            if ($markSent) {
                if ($entity instanceof Quote && $entity->status_id === Quote::STATUS_DRAFT) {
                    $entity->status_id = Quote::STATUS_SENT;
                    $entity->last_sent_date = now()->format('Y-m-d');
                } elseif ($entity instanceof Invoice && $entity->status_id === Invoice::STATUS_DRAFT) {
                    $entity->status_id = Invoice::STATUS_SENT;
                    $entity->last_sent_date = now()->format('Y-m-d');
                }
            }
            $entity->save();
        }

        return $approval->fresh();
    }

    public function reject(Approval $approval, ?int $reviewerId = null, ?string $reason = null): Approval
    {
        $approval->status = Approval::STATUS_REJECTED;
        $approval->reviewed_by = $reviewerId;
        $approval->reviewed_at = now();
        $approval->review_notes = $reason;
        $approval->save();

        $entity = $approval->resolveEntity();
        if ($entity) {
            $entity->private_notes = trim(($entity->private_notes ?? '') . "\n[REJECTED] " . ($reason ?: 'Needs revision'));
            $entity->save();
        }

        return $approval->fresh();
    }

    public function canSendToClient(string $type, int $entityId): bool
    {
        $approval = Approval::where('approvable_type', $type)
            ->where('approvable_id', $entityId)
            ->first();

        if (!$approval) {
            return true;
        }

        return $approval->status === Approval::STATUS_APPROVED;
    }

    private function assertValidType(string $type): void
    {
        if (!in_array($type, ['quote', 'invoice'], true)) {
            throw new DomainException("Unsupported approvable type '{$type}'. Expected 'quote' or 'invoice'.");
        }
    }
}
