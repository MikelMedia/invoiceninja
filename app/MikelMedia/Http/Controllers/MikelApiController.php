<?php

namespace App\MikelMedia\Http\Controllers;

use App\Http\Controllers\Controller;
use App\MikelMedia\Models\Approval;
use App\MikelMedia\Models\PaymentPlan;
use App\MikelMedia\Models\PaymentPlanInstallment;
use App\MikelMedia\Models\SplitBill;
use App\MikelMedia\Services\AiProposalEngineService;
use App\MikelMedia\Services\ApprovalWorkflowService;
use App\MikelMedia\Services\ClientOnboardingService;
use App\MikelMedia\Services\PaymentPlanService;
use App\MikelMedia\Services\PitchSealBridgeService;
use App\MikelMedia\Services\RetainerMonitorService;
use App\MikelMedia\Services\SplitBillingService;
use App\MikelMedia\Services\TwentyCrmBridgeService;
use App\Models\Company;
use App\Models\CompanyToken;
use App\Models\Invoice;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MikelApiController extends Controller
{
    public function __construct(
        private readonly AiProposalEngineService $proposalEngine,
        private readonly ApprovalWorkflowService $approvalWorkflow,
        private readonly PaymentPlanService $paymentPlans,
        private readonly SplitBillingService $splitBilling,
        private readonly RetainerMonitorService $retainers,
        private readonly TwentyCrmBridgeService $twentyBridge,
        private readonly PitchSealBridgeService $pitchSeal,
        private readonly ClientOnboardingService $onboarding,
    ) {
    }

    public function catalog(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized or no company configured.'], 401);
        }

        return response()->json([
            'company' => $company->present()->name(),
            'mcp_enabled' => (bool) config('mcp.enabled', env('MCP_ENABLED', false)),
            'mcp_url' => url('/api/v1/mcp'),
            'services' => $this->proposalEngine->loadCatalog($company),
        ]);
    }

    public function proposalFromNotes(Request $request): JsonResponse
    {
        [$company, $userId] = $this->resolveCompanyContext($request, allowWebhookSecret: true);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized: provide X-API-TOKEN or X-MIKEL-WEBHOOK-SECRET.'], 401);
        }

        $payload = $request->all();
        $brief = $this->proposalEngine->normalizeIncomingPayload($payload);
        $isTwentyWebhook = isset($payload['eventName'], $payload['record']) && is_array($payload['record']);

        if (trim($brief['meeting_notes']) === '') {
            if ($isTwentyWebhook) {
                return response()->json([
                    'status' => 'ignored',
                    'reason' => 'Empty note body; will trigger once notes and #propuesta are saved.',
                ], 200);
            }
            return response()->json(['error' => 'meeting_notes (or TwentyCRM record.bodyV2.markdown) is required.'], 422);
        }

        if ($isTwentyWebhook) {
            $triggerText = mb_strtolower($brief['title'] . "\n" . $brief['meeting_notes']);
            if (!preg_match('/(#propuesta|\bpropuesta\b|\bcotizaci[oó]n\b|#proposal|\bproposal\b|#quote)/iu', $triggerText)) {
                return response()->json([
                    'status' => 'ignored',
                    'reason' => 'Regular CRM note ignored. Include #propuesta (or "propuesta") to generate an Invoice Ninja quote.',
                ], 200);
            }

            if (!empty($brief['crm_reference'])) {
                $existing = Approval::where('company_id', $company->id)
                    ->where('crm_reference', $brief['crm_reference'])
                    ->first();
                if ($existing) {
                    return response()->json([
                        'status' => 'already_processed',
                        'approval_id' => $existing->id,
                        'approval_status' => $existing->status,
                        'review_url' => url('/mikel?tab=approvals'),
                    ], 200);
                }
            }
        }

        $result = $this->proposalEngine->generateProposalFromNotes($company, $userId, $payload);

        return response()->json([
            'status' => 'pending_approval',
            'quote_id' => $result['quote']->id,
            'quote_hashed_id' => $result['quote']->hashed_id,
            'quote_number' => $result['quote']->number,
            'amount' => $result['quote']->amount,
            'client' => $result['quote']->client?->name,
            'approval_id' => $result['approval']->id,
            'review_url' => url('/mikel?tab=approvals'),
            'analysis' => $result['analysis'],
        ], 201);
    }

    public function calcomWebhook(Request $request): JsonResponse
    {
        $calSecret = (string) config('mikel_media.twenty.calcom_secret', '');
        $fallbackSecret = (string) config('mikel_media.webhook_secret', '');
        $sigHeader = (string) $request->header('X-Cal-Signature-256', '');
        $provided = (string) ($request->header('X-MIKEL-WEBHOOK-SECRET') ?: $request->query('webhook_secret', ''));

        $authorized = false;
        if ($calSecret !== '' && $sigHeader !== '') {
            $computed = hash_hmac('sha256', $request->getContent(), $calSecret);
            $authorized = hash_equals($computed, $sigHeader);
        }
        if (!$authorized && $calSecret !== '' && $provided !== '') {
            $authorized = hash_equals($calSecret, $provided);
        }
        if (!$authorized && $fallbackSecret !== '' && $provided !== '') {
            $authorized = hash_equals($fallbackSecret, $provided);
        }

        if (!$authorized) {
            return response()->json(['error' => 'Unauthorized Cal.com webhook signature.'], 401);
        }

        try {
            $result = $this->twentyBridge->handleCalcomWebhook($request->all());
            return response()->json($result, 200);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function yogurtBridge(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request, allowWebhookSecret: true);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized: provide X-MIKEL-WEBHOOK-SECRET or X-API-TOKEN.'], 401);
        }

        try {
            $result = $this->twentyBridge->handleYogurtSync($request->all());
            return response()->json($result, 201);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function pitchsealWebhook(Request $request): JsonResponse
    {
        $psSecret = (string) config('mikel_media.pitchseal.webhook_secret', '');
        $fallbackSecret = (string) config('mikel_media.webhook_secret', '');
        $sigHeader = (string) $request->header('X-PitchSeal-Signature', '');
        $provided = (string) ($request->header('X-MIKEL-WEBHOOK-SECRET') ?: $request->query('webhook_secret', ''));

        $authorized = false;
        if ($psSecret !== '' && $sigHeader !== '') {
            $computed = hash('sha256', $psSecret . $request->getContent());
            $authorized = hash_equals($computed, $sigHeader);
        }
        if (!$authorized && $psSecret !== '' && $provided !== '') {
            $authorized = hash_equals($psSecret, $provided);
        }
        if (!$authorized && $fallbackSecret !== '' && $provided !== '') {
            $authorized = hash_equals($fallbackSecret, $provided);
        }

        if (!$authorized) {
            return response()->json(['error' => 'Unauthorized PitchSeal webhook signature.'], 401);
        }

        try {
            $result = $this->pitchSeal->handleWebhook($request->all());
            return response()->json($result, 200);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function listApprovals(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $items = Approval::where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (Approval $a) {
                $entity = $a->resolveEntity();
                return [
                    'id' => $a->id,
                    'status' => $a->status,
                    'source' => $a->source,
                    'approvable_type' => $a->approvable_type,
                    'approvable_id' => $a->approvable_id,
                    'entity_number' => $entity?->number,
                    'entity_amount' => $entity?->amount,
                    'client_name' => $entity?->client?->name,
                    'ai_rationale' => $a->ai_rationale,
                    'reviewed_at' => $a->reviewed_at?->toIso8601String(),
                    'created_at' => $a->created_at?->toIso8601String(),
                ];
            });

        return response()->json(['data' => $items]);
    }

    public function approve(Request $request, Approval $approval): JsonResponse
    {
        [$company, $userId] = $this->resolveCompanyContext($request);
        if (!$company || $approval->company_id !== $company->id) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $updated = $this->approvalWorkflow->approve(
                $approval,
                $userId,
                $request->input('review_notes'),
                (bool) $request->boolean('mark_sent', false)
            );
            return response()->json(['data' => $updated]);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function reject(Request $request, Approval $approval): JsonResponse
    {
        [$company, $userId] = $this->resolveCompanyContext($request);
        if (!$company || $approval->company_id !== $company->id) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $updated = $this->approvalWorkflow->reject($approval, $userId, $request->input('reason'));
        return response()->json(['data' => $updated]);
    }

    public function listPaymentPlans(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $plans = PaymentPlan::with('installments')
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $plans]);
    }

    public function createPaymentPlan(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'template' => ['nullable', 'string', 'in:50_50,30_40_30,monthly_3,monthly_6,custom'],
            'start_date' => ['nullable', 'date'],
            'name' => ['nullable', 'string', 'max:255'],
            'installments' => ['nullable', 'array'],
        ]);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($validated['invoice_id']);

        try {
            $plan = $this->paymentPlans->createForInvoice(
                $invoice,
                $validated['template'] ?? '50_50',
                $validated['start_date'] ?? null,
                $validated['installments'] ?? null,
                $validated['name'] ?? null
            );
            return response()->json(['data' => $plan], 201);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function markInstallmentPaid(Request $request, PaymentPlanInstallment $installment): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company || $installment->plan->company_id !== $company->id) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $plan = $this->paymentPlans->markInstallmentPaid($installment);
        return response()->json(['data' => $plan]);
    }

    public function listSplitBills(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $splits = SplitBill::with(['allocations.client', 'allocations.childInvoice'])
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SplitBill $sb) => [
                'split_bill' => $sb,
                'summary' => $this->splitBilling->computeSummary($sb),
            ]);

        return response()->json(['data' => $splits]);
    }

    public function createSplitBill(Request $request): JsonResponse
    {
        [$company, $userId] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'split_mode' => ['required', 'string', 'in:percentage,fixed'],
            'title' => ['nullable', 'string', 'max:255'],
            'generate_invoices' => ['nullable', 'boolean'],
            'allocations' => ['required', 'array', 'min:2'],
            'allocations.*.client_id' => ['required', 'integer'],
            'allocations.*.percentage' => ['nullable', 'numeric', 'min:0.01', 'max:99.99'],
            'allocations.*.amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($validated['invoice_id']);

        try {
            $split = $this->splitBilling->createSplitBill(
                $invoice,
                $userId,
                $validated['split_mode'],
                $validated['allocations'],
                $validated['title'] ?? null,
                (bool) ($validated['generate_invoices'] ?? true)
            );
            return response()->json([
                'data' => $split,
                'summary' => $this->splitBilling->computeSummary($split),
            ], 201);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function listRetainers(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return response()->json(['data' => $this->retainers->getClientRetainerStatus($company->id)]);
    }

    public function upsertRetainer(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'client_id' => ['required', 'integer'],
            'min_balance' => ['required', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $alert = $this->retainers->upsertAlert(
            $company->id,
            (int) $validated['client_id'],
            (float) $validated['min_balance'],
            (bool) ($validated['is_active'] ?? true)
        );

        return response()->json(['data' => $alert]);
    }

    public function triggerOnboarding(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request, allowWebhookSecret: true);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($validated['invoice_id']);

        $result = $this->onboarding->triggerOnboardingForInvoice(
            $invoice,
            isset($validated['paid_amount']) ? (float) $validated['paid_amount'] : null
        );

        return response()->json($result, 200);
    }

    public function projectCloseout(Request $request): JsonResponse
    {
        [$company] = $this->resolveCompanyContext($request, allowWebhookSecret: true);
        if (!$company) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'client_name' => ['required', 'string', 'max:180'],
            'contact_name' => ['nullable', 'string', 'max:140'],
            'contact_email' => ['nullable', 'email'],
            'project_title' => ['required', 'string', 'max:200'],
            'case_study_problem' => ['nullable', 'string'],
            'case_study_solution' => ['nullable', 'string'],
            'case_study_results' => ['nullable', 'string'],
            'outcome' => ['nullable', 'in:closed,renew,upsell'],
            'renewal_amount' => ['nullable', 'numeric', 'min:0'],
            'send_client_email' => ['nullable', 'boolean'],
        ]);

        $result = $this->onboarding->triggerProjectCloseout($validated);

        return response()->json($result, 200);
    }

    /**
     * Resolve Invoice Ninja Company & User via X-API-TOKEN, Bearer token, or TwentyCRM webhook secret.
     *
     * @return array{0:?Company, 1:int}
     */
    private function resolveCompanyContext(Request $request, bool $allowWebhookSecret = false): array
    {
        $rawToken = $request->header('X-API-TOKEN') ?: $request->bearerToken();
        if ($rawToken) {
            $companyToken = CompanyToken::where('token', $rawToken)->first();
            if ($companyToken && $companyToken->company) {
                return [$companyToken->company, (int) $companyToken->user_id];
            }
        }

        if ($allowWebhookSecret) {
            $expected = (string) config('mikel_media.webhook_secret', '');
            $provided = (string) ($request->header('X-MIKEL-WEBHOOK-SECRET') ?: $request->query('webhook_secret', ''));
            $isValidSecret = $expected !== '' && $provided !== '' && hash_equals($expected, $provided);

            // Native TwentyCRM HMAC-SHA256 webhook signature: HMAC(secret, "<timestamp>:<raw_json_body>")
            if (!$isValidSecret && $expected !== '') {
                $twentySig = (string) $request->header('X-Twenty-Webhook-Signature', '');
                $twentyTs = (string) $request->header('X-Twenty-Webhook-Timestamp', '');
                if ($twentySig !== '' && $twentyTs !== '') {
                    $computed = hash_hmac('sha256', "{$twentyTs}:{$request->getContent()}", $expected);
                    $isValidSecret = hash_equals($computed, $twentySig);
                }
            }

            if ($isValidSecret) {
                $company = Company::withoutGlobalScopes()->first();
                $userId = (int) ($company?->owner()?->id ?? 1);
                return [$company, $userId];
            }
        }

        return [null, 0];
    }
}
