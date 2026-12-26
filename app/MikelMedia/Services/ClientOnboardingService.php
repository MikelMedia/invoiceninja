<?php

namespace App\MikelMedia\Services;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ClientOnboardingService
{
    public function __construct(
        private readonly AiProposalEngineService $proposalEngine,
        private readonly TwentyCrmBridgeService $twentyBridge,
        private readonly TaskViewBridgeService $taskView,
        private readonly TelegramNotifierService $telegram,
    ) {
    }

    /**
     * Classify an invoice's line items into:
     * - Carril A (`needs_review`): Social Media, Ads, Reels, Contenido, Fotografía -> review.mikel.media (+ TaskView via Review)
     * - Carril B (`needs_project_milestones`): Web, A.I./Soluciones, Consultoría, Talleres -> TaskView Milestones + Case Study + Exit
     * Also derives exact TwentyCRM `servicios`, `tipoCliente`, and `monthly_amount`.
     */
    public function classifyInvoice(Invoice $invoice): array
    {
        $company = Company::withoutGlobalScopes()->find($invoice->company_id);
        $catalog = $company ? $this->proposalEngine->loadCatalog($company) : config('mikel_media.services', []);
        $catalogByKey = collect($catalog)->keyBy(fn ($s) => strtoupper((string) ($s['product_key'] ?? '')));

        $reviewCategories = (array) config('mikel_media.onboarding.review_categories', ['redes_sociales', 'mercadeo', 'contenido', 'plan_2027', 'fotografia']);
        $projectCategories = (array) config('mikel_media.onboarding.project_categories', ['web', 'soluciones', 'consultoria', 'talleres']);

        $needsReview = false;
        $needsProject = false;
        $servicios = [];
        $monthlyAmount = 0.0;
        $onceAmount = 0.0;
        $names = [];
        $bulletLines = [];
        $hasPodcast = false;
        $hasTaller = false;
        $hasConsultoria = false;
        $hasWeb = false;
        $hasRedes = false;

        foreach ((array) ($invoice->line_items ?? []) as $rawItem) {
            $item = is_array($rawItem) ? $rawItem : (array) $rawItem;
            $sku = strtoupper(trim((string) ($item['product_key'] ?? '')));
            $notes = trim((string) ($item['notes'] ?? ''));
            $firstLine = trim(explode("\n", $notes, 2)[0] ?? '');
            $qty = max(1.0, (float) ($item['quantity'] ?? 1));
            $cost = (float) ($item['cost'] ?? 0);
            $lineTotal = round((float) ($item['line_total'] ?? ($qty * $cost)), 2);

            $cat = $catalogByKey->get($sku);
            $category = strtolower((string) ($cat['category'] ?? $this->inferCategory($sku, $notes)));
            $billingCycle = strtolower((string) ($cat['billing_cycle'] ?? 'one_time'));
            $displayName = (string) ($cat['name'] ?? ($firstLine !== '' ? $firstLine : ($sku ?: 'Servicio Mikel Media')));

            $names[] = $displayName;
            $bulletLines[] = "- {$displayName} (\$" . number_format($lineTotal, 2) . ($billingCycle === 'monthly' ? '/mes' : '') . ')';

            if ($billingCycle === 'monthly') {
                $monthlyAmount += $lineTotal;
            } else {
                $onceAmount += $lineTotal;
            }

            if (in_array($category, $reviewCategories, true)) {
                $needsReview = true;
            }
            if (in_array($category, $projectCategories, true)) {
                $needsProject = true;
            }

            // Map to exact verified TwentyCRM `servicios` multi-select enum
            if (in_array($category, ['redes_sociales', 'plan_2027', 'contenido', 'fotografia'], true)) {
                if (str_contains($sku, 'PODCAST') || str_contains(Str::lower($displayName), 'podcast')) {
                    $servicios[] = 'PODCAST';
                    $hasPodcast = true;
                } else {
                    $servicios[] = 'REDES';
                    $hasRedes = true;
                }
            }
            if ($category === 'mercadeo' || $category === 'plan_2027') {
                $servicios[] = 'ANUNCIOS';
            }
            if ($category === 'web') {
                $servicios[] = 'WEB';
                $hasWeb = true;
            }
            if ($category === 'consultoria' || $category === 'soluciones') {
                $servicios[] = 'CONSULTORIA';
                $hasConsultoria = true;
            }
            if ($category === 'talleres') {
                $servicios[] = 'TALLER';
                $hasTaller = true;
            }
        }

        // Default to project milestones if an ad-hoc invoice didn't match any known SKU
        if (!$needsReview && !$needsProject) {
            $needsProject = true;
        }

        $track = match (true) {
            $needsReview && $needsProject => 'hybrid',
            $needsReview => 'review_content',
            default => 'project_milestones',
        };

        $tipoCliente = match (true) {
            $hasRedes => 'NEGOCIO_LOCAL',
            $hasPodcast => 'PODCAST',
            $hasTaller => 'ORGANIZACION',
            $hasConsultoria => 'CONSULTORIA_AI',
            $hasWeb => 'PROYECTO_WEB',
            default => 'NEGOCIO_LOCAL',
        };

        $reviewServices = [];
        if ($monthlyAmount > 0) {
            $reviewServices[] = [
                'part' => 'monthly',
                'name' => Str::limit(implode(' + ', array_slice($names, 0, 2)) ?: 'Retainer Mensual', 200, ''),
                'amountCents' => (int) round($monthlyAmount * 100),
            ];
        }
        if ($onceAmount > 0) {
            $reviewServices[] = [
                'part' => 'once',
                'name' => Str::limit(implode(' + ', array_slice($names, 0, 2)) ?: 'Servicios Únicos', 200, ''),
                'amountCents' => (int) round($onceAmount * 100),
            ];
        }

        return [
            'track' => $track,
            'needs_review' => $needsReview,
            'needs_project_milestones' => $needsProject,
            'servicios' => array_values(array_unique($servicios)),
            'tipo_cliente' => $tipoCliente,
            'monthly_amount' => round($monthlyAmount, 2),
            'once_amount' => round($onceAmount, 2),
            'plan_summary' => Str::limit(implode(' + ', $names) ?: 'Servicios Mikel Media', 200, ''),
            'items_markdown' => implode("\n", $bulletLines),
            'review_services' => array_slice($reviewServices, 0, 2),
        ];
    }

    /**
     * Full post-payment orchestration triggered by `PaymentWasCreated` (or manual replay):
     * 1. Operations & Finance -> TwentyCRM payment ledger + CUSTOMER stage + Company profile
     * 2. Carril A (Social Media / Content / Reels) -> Review webhook (`review.mikel.media/api/hooks/cliente`)
     * 3. Carril B (Projects) -> TaskView 5-list Milestones + Case Study + Exit + Renewal board
     * 4. Welcome + Kick-Off email (once per invoice)
     * 5. Real-time Telegram summary
     */
    public function handlePaymentCreated(Payment $payment): array
    {
        $payment->loadMissing(['client.contacts', 'invoices']);
        $client = $payment->client;
        $invoice = $payment->invoices->first();

        $clientName = trim((string) ($client?->name ?: 'Cliente Mikel Media'));
        $primaryContact = $client?->contacts?->firstWhere('is_primary', true) ?? $client?->contacts?->first();
        $contactName = trim((string) (trim(($primaryContact?->first_name ?? '') . ' ' . ($primaryContact?->last_name ?? '')) ?: $clientName));
        $contactEmail = strtolower(trim((string) ($primaryContact?->email ?? '')));
        $contactPhone = trim((string) ($primaryContact?->phone ?? '')) ?: null;

        $amountPaid = round((float) $payment->amount, 2);
        $invoiceNumber = (string) ($invoice?->number ?? '');
        $invoiceTotal = $invoice ? round((float) $invoice->amount, 2) : $amountPaid;
        $remainingBalance = $invoice ? max(0.0, round((float) $invoice->balance, 2)) : 0.0;
        $paymentRef = trim((string) ($payment->transaction_reference ?? ''));
        $paidAt = $payment->date
            ? (string) $payment->date
            : now()->toIso8601String();

        $classification = $invoice
            ? $this->classifyInvoice($invoice)
            : [
                'track' => 'project_milestones',
                'needs_review' => false,
                'needs_project_milestones' => false,
                'servicios' => [],
                'tipo_cliente' => 'NEGOCIO_LOCAL',
                'monthly_amount' => 0.0,
                'once_amount' => $amountPaid,
                'plan_summary' => 'Pago recibido',
                'items_markdown' => '',
                'review_services' => [],
            ];

        $trackLabel = match ($classification['track']) {
            'hybrid' => 'Híbrido (Review + Proyecto TaskView)',
            'review_content' => 'Social Media / Contenido (Review + TaskView)',
            default => 'Proyecto por Milestones (TaskView)',
        };

        $invoiceNotes = (string) ($invoice?->private_notes ?? '');
        $clientNotes = (string) ($client?->private_notes ?? '');
        $paymentMarker = "[MM_PAY_CRM:{$payment->id}]";
        $isFirstOnboarding = !str_contains($invoiceNotes, '[MM_WELCOME_SENT]');

        // 1. Operations & Finance -> TwentyCRM payment record
        $crmResult = ['status' => 'skipped'];
        if (!str_contains($invoiceNotes, $paymentMarker) && $this->twentyBridge->isConfigured()) {
            try {
                $crmResult = $this->twentyBridge->recordPaymentInCrm([
                    'client_name' => $clientName,
                    'contact_name' => $contactName,
                    'contact_email' => $contactEmail,
                    'amount_paid' => $amountPaid,
                    'invoice_number' => $invoiceNumber,
                    'invoice_total' => $invoiceTotal,
                    'remaining_balance' => $remainingBalance,
                    'payment_reference' => $paymentRef,
                    'paid_at' => $paidAt,
                    'servicios' => $classification['servicios'],
                    'tipo_cliente' => $classification['tipo_cliente'],
                    'mensualidad' => $classification['monthly_amount'] > 0 ? $classification['monthly_amount'] : null,
                    'track_summary' => $trackLabel,
                    'items_summary' => $classification['items_markdown'],
                    'is_first_payment' => $isFirstOnboarding,
                ]);
                if ($invoice) {
                    $invoiceNotes = trim($invoiceNotes . "\n{$paymentMarker}");
                }
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia Onboarding] TwentyCRM payment sync failed', [
                    'payment_id' => $payment->id,
                    'error' => $e->getMessage(),
                ]);
                $crmResult = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // 2. Onboarding Router (Carril A: Review | Carril B: TaskView Milestones)
        $reviewResult = ['status' => 'not_applicable'];
        $taskviewResult = ['status' => 'not_applicable'];
        $welcomeResult = ['status' => 'skipped'];

        if (config('mikel_media.onboarding.enabled', true) && $invoice) {
            // Carril A: Social Media / Mercadeo / Contenido / Reels -> Review
            if ($classification['needs_review']) {
                if (str_contains($clientNotes, '[MM_ONBOARDED_REVIEW]')) {
                    $reviewResult = ['status' => 'already_onboarded'];
                } elseif ($this->isReviewHookConfigured() && $contactEmail !== '') {
                    try {
                        $reviewResult = $this->sendToReviewHook(
                            invoice: $invoice,
                            clientName: $clientName,
                            contactName: $contactName,
                            contactEmail: $contactEmail,
                            contactPhone: $contactPhone,
                            amountPaid: $amountPaid,
                            classification: $classification,
                            crmIds: $crmResult
                        );
                        $clientNotes = trim($clientNotes . "\n[MM_ONBOARDED_REVIEW]");
                    } catch (\Throwable $e) {
                        Log::warning('[MikelMedia Onboarding] Review hook failed', [
                            'invoice_id' => $invoice->id,
                            'error' => $e->getMessage(),
                        ]);
                        $reviewResult = ['status' => 'error', 'error' => $e->getMessage()];
                    }
                } elseif ($this->taskView->isConfigured() && !str_contains($clientNotes, '[MM_ONBOARDED_CONTENT_TV]')) {
                    try {
                        $reviewResult = $this->taskView->provisionContentFallbackWorkspace([
                            'client_name' => $clientName,
                        ]);
                        $clientNotes = trim($clientNotes . "\n[MM_ONBOARDED_CONTENT_TV]");
                    } catch (\Throwable $e) {
                        Log::warning('[MikelMedia Onboarding] TaskView content fallback failed', ['error' => $e->getMessage()]);
                        $reviewResult = ['status' => 'error', 'error' => $e->getMessage()];
                    }
                } else {
                    $reviewResult = ['status' => 'skipped', 'reason' => 'Review hook secret or contact email missing'];
                }
            }

            // Carril B: Proyectos (Web / Soluciones A.I. / Consultoría / Talleres) -> TaskView Milestones
            if ($classification['needs_project_milestones']) {
                if (str_contains($invoiceNotes, '[MM_ONBOARDED_PROJECT]')) {
                    $taskviewResult = ['status' => 'already_onboarded'];
                } elseif ($this->taskView->isConfigured()) {
                    try {
                        $taskviewResult = $this->taskView->provisionProjectWorkspace([
                            'client_name' => $clientName,
                            'invoice_number' => $invoiceNumber,
                            'plan_summary' => $classification['plan_summary'],
                            'items_markdown' => $classification['items_markdown'],
                        ]);
                        $invoiceNotes = trim($invoiceNotes . "\n[MM_ONBOARDED_PROJECT:" . ($taskviewResult['goal_id'] ?? 'ok') . ']');
                    } catch (\Throwable $e) {
                        Log::warning('[MikelMedia Onboarding] TaskView project provisioning failed', [
                            'invoice_id' => $invoice->id,
                            'error' => $e->getMessage(),
                        ]);
                        $taskviewResult = ['status' => 'error', 'error' => $e->getMessage()];
                    }
                } else {
                    $taskviewResult = ['status' => 'skipped', 'reason' => 'TaskView not configured'];
                }
            }

            // 3. Welcome & Kick-Off Email (once per invoice)
            if (
                config('mikel_media.onboarding.auto_send_welcome', true)
                && $contactEmail !== ''
                && !str_contains($invoiceNotes, '[MM_WELCOME_SENT]')
            ) {
                try {
                    $this->sendWelcomeKickoffEmail(
                        contactName: $contactName,
                        contactEmail: $contactEmail,
                        clientName: $clientName,
                        invoiceNumber: $invoiceNumber,
                        amountPaid: $amountPaid,
                        needsReview: (bool) $classification['needs_review']
                    );
                    $invoiceNotes = trim($invoiceNotes . "\n[MM_WELCOME_SENT]");
                    $welcomeResult = ['status' => 'sent'];
                } catch (\Throwable $e) {
                    Log::warning('[MikelMedia Onboarding] Welcome email failed', ['error' => $e->getMessage()]);
                    $welcomeResult = ['status' => 'error', 'error' => $e->getMessage()];
                }
            }
        }

        // Persist idempotency markers silently without firing recursive observers
        if ($invoice && $invoiceNotes !== (string) $invoice->private_notes) {
            $invoice->private_notes = $invoiceNotes;
            $invoice->saveQuietly();
        }
        if ($client && $clientNotes !== (string) $client->private_notes) {
            $client->private_notes = $clientNotes;
            $client->saveQuietly();
        }

        // 4. Unified Telegram Operations Alert
        $this->notifyPaymentTelegram(
            clientName: $clientName,
            amountPaid: $amountPaid,
            invoiceNumber: $invoiceNumber,
            paymentRef: $paymentRef,
            trackLabel: $trackLabel,
            crmResult: $crmResult,
            reviewResult: $reviewResult,
            taskviewResult: $taskviewResult
        );

        return [
            'status' => 'processed',
            'track' => $classification['track'],
            'crm' => $crmResult,
            'review' => $reviewResult,
            'taskview' => $taskviewResult,
            'welcome_email' => $welcomeResult,
        ];
    }

    /**
     * Trigger onboarding directly from an Invoice (e.g. manual button in Mikel Hub or API replay).
     */
    public function triggerOnboardingForInvoice(Invoice $invoice, ?float $paidAmount = null): array
    {
        $invoice->loadMissing(['client.contacts', 'payments']);
        $payment = $invoice->payments->sortByDesc('id')->first();
        if ($payment) {
            return $this->handlePaymentCreated($payment);
        }

        // Synthesize an unsaved Payment wrapper so manual onboarding (e.g. ATH Móvil / cash) runs the exact same router
        $synthetic = new Payment();
        $synthetic->id = 0;
        $synthetic->company_id = $invoice->company_id;
        $synthetic->client_id = $invoice->client_id;
        $synthetic->amount = $paidAmount ?? max(0.0, (float) $invoice->amount - (float) $invoice->balance) ?: (float) $invoice->amount;
        $synthetic->date = now()->format('Y-m-d');
        $synthetic->transaction_reference = 'MANUAL-ONBOARDING-' . ($invoice->number ?: $invoice->id);
        $synthetic->setRelation('client', $invoice->client);
        $synthetic->setRelation('invoices', collect([$invoice]));

        return $this->handlePaymentCreated($synthetic);
    }

    /**
     * Trigger Project Closeout: Case Study documentation in TwentyCRM + Exit Interview / Review / Renewal or 60-day task.
     */
    public function triggerProjectCloseout(array $input): array
    {
        $clientName = trim((string) ($input['client_name'] ?? 'Cliente Mikel Media'));
        $contactName = trim((string) ($input['contact_name'] ?? $clientName));
        $contactEmail = strtolower(trim((string) ($input['contact_email'] ?? '')));
        $projectTitle = trim((string) ($input['project_title'] ?? "Proyecto {$clientName}"));
        $problem = trim((string) ($input['case_study_problem'] ?? ''));
        $solution = trim((string) ($input['case_study_solution'] ?? ''));
        $results = trim((string) ($input['case_study_results'] ?? ''));
        $outcome = strtolower(trim((string) ($input['outcome'] ?? 'closed'))); // closed | renew | upsell
        $sendClientEmail = (bool) ($input['send_client_email'] ?? false);

        $exitUrl = (string) config('mikel_media.onboarding.exit_interview_url', 'https://cal.com/mikelmartinez');
        $googleReviewUrl = (string) config('mikel_media.onboarding.google_review_url', '');

        $crmNote = null;
        $followupTask = null;
        $renewalOpp = null;

        if ($this->twentyBridge->isConfigured()) {
            $companyId = $this->twentyBridge->findOrCreateCompany($clientName);
            $person = $contactEmail !== ''
                ? $this->twentyBridge->findOrCreatePerson($contactEmail, $contactName, $clientName)
                : null;
            if (!empty($person['companyId'])) {
                $companyId = (string) $person['companyId'];
            }
            $opp = $this->twentyBridge->findLatestOpportunity($companyId, $person['id'] ?? null);

            $md = [
                "### 🏁 Cierre de Proyecto & Borrador de Case Study — {$projectTitle}",
                "- **Cliente:** {$clientName}" . ($contactEmail !== '' ? " ({$contactEmail})" : ''),
                "- **Resultado comercial:** `{$outcome}`",
            ];
            if ($problem !== '') {
                $md[] = "\n#### 1. Punto de partida (Antes)\n{$problem}";
            }
            if ($solution !== '') {
                $md[] = "\n#### 2. Qué construimos / implementamos\n{$solution}";
            }
            if ($results !== '') {
                $md[] = "\n#### 3. Resultados y métricas\n{$results}";
            }
            $md[] = "\n#### Checklist de Cierre\n- [ ] Exit Interview (Cal.com: {$exitUrl})\n- [ ] Permiso para publicar Case Study y logo\n- [ ] Google Review / Testimonio solicitado" . ($googleReviewUrl !== '' ? " ({$googleReviewUrl})" : '') . "\n- [ ] Siguiente paso comercial definido (`{$outcome}`)";

            $crmNote = $this->twentyBridge->createNoteForTargets(
                "🏁 Cierre & Case Study — {$projectTitle}",
                implode("\n", $md),
                $person['id'] ?? null,
                $companyId,
                $opp['id'] ?? null
            );

            if (in_array($outcome, ['renew', 'upsell'], true)) {
                $renewalOpp = $this->twentyBridge->createOpportunity(
                    name: "{$clientName} — " . ($outcome === 'renew' ? 'Renovación' : 'Fase 2 / Upsell'),
                    stage: 'NEW',
                    companyId: $companyId,
                    personId: $person['id'] ?? null,
                    amountUsd: isset($input['renewal_amount']) ? (float) $input['renewal_amount'] : null,
                    servicios: null,
                    proximoPaso: 'Preparar propuesta de renovación / Fase 2 tras cierre de proyecto',
                    proximoPasoFecha: now()->addDays(3)->format('Y-m-d')
                );
            } else {
                $followupTask = $this->twentyBridge->createTaskForTargets(
                    "Reconexión 60d — {$clientName}",
                    "Han pasado 60 días desde el cierre de **{$projectTitle}**. Enviar mensaje de servicio: \"¿Cómo sigue todo y en qué te puedo servir?\"",
                    now()->addDays(60)->toIso8601String(),
                    $person['id'] ?? null,
                    $companyId,
                    $opp['id'] ?? null
                );
            }
        }

        $emailed = false;
        if ($sendClientEmail && $contactEmail !== '') {
            $eName = e($contactName);
            $eProj = e($projectTitle);
            $reviewBlock = $googleReviewUrl !== ''
                ? "<p style=\"margin:16px 0;\">Si te gustó trabajar con nosotros, nos ayudaría muchísimo una reseña breve en Google:<br><a href=\"" . e($googleReviewUrl) . "\" style=\"display:inline-block;margin-top:8px;background:#16243d;color:#f1f5f9;border:1px solid rgba(114,152,200,0.35);text-decoration:none;font-weight:600;padding:11px 18px;border-radius:8px;\">Dejar Reseña en Google</a></p>"
                : '';

            $html = <<<HTML
<!doctype html>
<html lang="es">
<body style="margin:0;padding:24px;background:#080f1d;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#f1f5f9;">
  <div style="max-width:600px;margin:0 auto;background:#0f1a2e;border:1px solid rgba(114,152,200,0.25);border-radius:14px;overflow:hidden;">
    <div style="padding:24px 28px;border-bottom:2px solid #4ebfbf;background:#080f1d;">
      <div style="font-size:12px;letter-spacing:0.14em;text-transform:uppercase;color:#4ebfbf;font-weight:700;">Mikel Media LLC · Cierre de Proyecto</div>
      <h1 style="margin:6px 0 0;font-size:21px;color:#ffffff;">¡Gracias por completar {$eProj}, {$eName}!</h1>
    </div>
    <div style="padding:26px 28px;line-height:1.6;color:#e2e8f0;">
      <p style="margin:0 0 16px;">Fue un gusto trabajar contigo en este proyecto. Me encantaría hacer una llamada rápida de cierre (15 min) para escuchar tu feedback, revisar resultados y ver en qué más te podemos servir hacia adelante.</p>
      <div style="margin:0 0 20px;">
        <a href="{$exitUrl}" style="display:inline-block;background:#4ebfbf;color:#041218;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:8px;">Agendar Exit Interview (15 min)</a>
      </div>
      {$reviewBlock}
      <p style="margin:18px 0 0;font-size:13px;color:#94a3b8;">Un abrazo,<br><strong>Mikel Martínez · Mikel Media</strong></p>
    </div>
  </div>
</body>
</html>
HTML;

            Mail::html($html, function ($m) use ($contactEmail, $projectTitle) {
                $m->to($contactEmail)->subject("Cierre de {$projectTitle} + Exit Interview — Mikel Media");
            });
            $emailed = true;
        }

        $this->telegram->send(
            "🏁 <b>Cierre de Proyecto registrado</b>\n<b>Cliente:</b> " . TelegramNotifierService::esc($clientName)
            . "\n<b>Proyecto:</b> " . TelegramNotifierService::esc($projectTitle)
            . "\n<b>Resultado:</b> <code>" . TelegramNotifierService::esc($outcome) . '</code>'
            . ($followupTask ? "\n📅 Tarea de reconexión a 60 días creada en TwentyCRM." : '')
            . ($emailed ? "\n✉️ Email de Exit Interview enviado al cliente." : ''),
            [['text' => '📋 Abrir TwentyCRM', 'url' => 'https://twenty.professionalchameleon.com']]
        );

        return [
            'status' => 'closed_out',
            'crm_note_id' => $crmNote['id'] ?? null,
            'followup_task_id' => $followupTask['id'] ?? null,
            'renewal_opportunity_id' => $renewalOpp['id'] ?? null,
            'emailed_client' => $emailed,
        ];
    }

    /**
     * Send signed HMAC-SHA256 onboarding payload to review.mikel.media/api/hooks/cliente
     * matching Review's exact `paidClientSchema` and `verifySignature()` format (`t=<unix>,v1=<hex>`).
     */
    private function sendToReviewHook(
        Invoice $invoice,
        string $clientName,
        string $contactName,
        string $contactEmail,
        ?string $contactPhone,
        float $amountPaid,
        array $classification,
        array $crmIds
    ): array {
        $hookUrl = (string) config('mikel_media.review.hook_url', 'https://review.mikel.media/api/hooks/cliente');
        $secret = (string) config('mikel_media.review.hook_secret', '');

        $proposalUrl = $this->extractPitchSealUrl($invoice) ?: rtrim((string) config('app.url', 'https://invoice.mikel.media'), '/');
        if (!str_starts_with($proposalUrl, 'https://')) {
            $proposalUrl = 'https://invoice.mikel.media';
        }

        $payload = [
            'proposalId' => Str::limit('in-inv-' . $invoice->id, 64, ''),
            'number' => Str::limit((string) ($invoice->number ?: ('INV-' . $invoice->id)), 32, ''),
            'lang' => 'es',
            'company' => Str::limit($clientName, 160, ''),
            'contact' => [
                'name' => Str::limit($contactName, 120, ''),
                'email' => Str::limit($contactEmail, 254, ''),
                'phone' => $contactPhone ? Str::limit($contactPhone, 32, '') : null,
            ],
            'signer' => null,
            'kind' => $classification['monthly_amount'] > 0 ? 'retainer' : 'project',
            'plan' => Str::limit((string) $classification['plan_summary'], 200, ''),
            'termMonths' => $classification['monthly_amount'] > 0 ? 3 : null,
            'monthly' => (int) round($classification['monthly_amount'] * 100),
            'initialPayment' => (int) round($amountPaid * 100),
            'contractValue' => (int) round(max((float) $invoice->amount, $amountPaid) * 100),
            'proposalUrl' => Str::limit($proposalUrl, 300, ''),
            'documensoDocumentId' => null,
            'twenty' => [
                'companyId' => $crmIds['company_id'] ?? null,
                'personId' => $crmIds['person_id'] ?? null,
                'opportunityId' => $crmIds['opportunity_id'] ?? null,
            ],
            'stripeCustomerId' => null,
            'paidAt' => now()->toIso8601String(),
            'test' => app()->environment('testing') || str_contains(Str::lower($clientName), 'prueba'),
        ];

        if (!empty($classification['review_services'])) {
            $payload['services'] = $classification['review_services'];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = time();
        $sig = hash_hmac('sha256', "{$ts}.{$body}", $secret);

        $resp = Http::timeout(15)
            ->withHeaders([
                'Content-Type' => 'application/json',
                'x-mm-signature' => "t={$ts},v1={$sig}",
                'User-Agent' => 'MikelMedia-InvoiceNinja/1.0',
            ])
            ->withBody($body, 'application/json')
            ->post($hookUrl);

        if (!$resp->successful()) {
            throw new \RuntimeException("Review hook HTTP {$resp->status()}: " . substr($resp->body(), 0, 250));
        }

        return [
            'status' => 'onboarded',
            'client_id' => data_get($resp->json(), 'clientId'),
            'created' => (bool) data_get($resp->json(), 'created', false),
        ];
    }

    private function sendWelcomeKickoffEmail(
        string $contactName,
        string $contactEmail,
        string $clientName,
        string $invoiceNumber,
        float $amountPaid,
        bool $needsReview
    ): void {
        $kickoffUrl = (string) config('mikel_media.onboarding.kickoff_url', 'https://cal.com/mikelmartinez');
        $reviewUrl = (string) config('mikel_media.review.public_url', 'https://review.mikel.media');
        $eName = e($contactName);
        $eClient = e($clientName);
        $eInv = e($invoiceNumber);
        $paidFmt = number_format($amountPaid, 2);

        $reviewSection = $needsReview
            ? "<p style=\"margin:14px 0 0;\"><strong>Tu portal de aprobaciones (Review):</strong> Recibirás tu acceso a <a href=\"{$reviewUrl}\" style=\"color:#4ebfbf;\">{$reviewUrl}</a>, donde verás tus guiones, artes, reels y calendario para aprobar o pedir cambios en un solo lugar.</p>"
            : '';

        $html = <<<HTML
<!doctype html>
<html lang="es">
<body style="margin:0;padding:24px;background:#080f1d;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#f1f5f9;">
  <div style="max-width:600px;margin:0 auto;background:#0f1a2e;border:1px solid rgba(114,152,200,0.25);border-radius:14px;overflow:hidden;">
    <div style="padding:24px 28px;border-bottom:2px solid #4ebfbf;background:#080f1d;">
      <div style="font-size:12px;letter-spacing:0.14em;text-transform:uppercase;color:#4ebfbf;font-weight:700;">Mikel Media LLC · Bienvenida</div>
      <h1 style="margin:6px 0 0;font-size:22px;color:#ffffff;">¡Bienvenido a bordo, {$eName}!</h1>
    </div>
    <div style="padding:26px 28px;line-height:1.6;color:#e2e8f0;">
      <p style="margin:0 0 14px;">Confirmamos tu pago de <strong>\${$paidFmt} USD</strong> (Factura <code>{$eInv}</code>) para <strong>{$eClient}</strong>. ¡Ya estamos listos para arrancar!</p>
      <p style="margin:0 0 18px;"><strong>Próximo paso:</strong> Agenda tu <strong>Kick-Off Meeting</strong> para establecer la fecha oficial de comienzo, recopilar accesos y alinear el calendario de trabajo.</p>
      <div style="margin:0 0 20px;">
        <a href="{$kickoffUrl}" style="display:inline-block;background:#4ebfbf;color:#041218;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:8px;">Agendar Kick-Off Meeting</a>
      </div>
      {$reviewSection}
      <p style="margin:20px 0 0;font-size:13px;color:#94a3b8;">¿Alguna duda antes del Kick-Off? Responde directo a este correo.<br><strong>— Equipo Mikel Media</strong></p>
    </div>
  </div>
</body>
</html>
HTML;

        Mail::html($html, function ($m) use ($contactEmail, $clientName) {
            $m->to($contactEmail)->subject("🚀 ¡Bienvenido a Mikel Media, {$clientName}! Agenda tu Kick-Off");
        });
    }

    private function notifyPaymentTelegram(
        string $clientName,
        float $amountPaid,
        string $invoiceNumber,
        string $paymentRef,
        string $trackLabel,
        array $crmResult,
        array $reviewResult,
        array $taskviewResult
    ): void {
        if (!$this->telegram->isConfigured()) {
            return;
        }

        $eClient = TelegramNotifierService::esc($clientName);
        $amt = number_format($amountPaid, 2);
        $invLine = $invoiceNumber !== '' ? "\n<b>Factura:</b> <code>" . TelegramNotifierService::esc($invoiceNumber) . '</code>' : '';
        $refLine = $paymentRef !== '' ? "\n<b>Ref:</b> <code>" . TelegramNotifierService::esc($paymentRef) . '</code>' : '';
        $crmStatus = (string) ($crmResult['status'] ?? 'skipped');
        $revStatus = (string) ($reviewResult['status'] ?? 'not_applicable');
        $tvStatus = (string) ($taskviewResult['status'] ?? 'not_applicable');

        $opsLines = [];
        $opsLines[] = "TwentyCRM: <code>{$crmStatus}</code>";
        if ($revStatus !== 'not_applicable') {
            $opsLines[] = "Review: <code>{$revStatus}</code>";
        }
        if ($tvStatus !== 'not_applicable') {
            $opsLines[] = "TaskView Proyecto: <code>{$tvStatus}</code>";
        }

        $this->telegram->send(
            "💰 <b>¡PAGO RECIBIDO!</b>\n<b>Cliente:</b> {$eClient}\n<b>Monto:</b> \${$amt} USD{$invLine}{$refLine}\n<b>Carril:</b> " . TelegramNotifierService::esc($trackLabel)
            . "\n<b>Automatizaciones:</b> " . implode(' · ', $opsLines),
            [
                ['text' => '💳 Invoice Ninja', 'url' => url('/payments')],
                ['text' => '📋 TwentyCRM', 'url' => 'https://twenty.professionalchameleon.com'],
            ]
        );
    }

    private function isReviewHookConfigured(): bool
    {
        return trim((string) config('mikel_media.review.hook_url', '')) !== ''
            && trim((string) config('mikel_media.review.hook_secret', '')) !== '';
    }

    private function extractPitchSealUrl(Invoice $invoice): ?string
    {
        $haystack = (string) ($invoice->public_notes . "\n" . $invoice->private_notes);
        if (preg_match('#https://[a-zA-Z0-9._-]+/p/[a-zA-Z0-9._-]+#', $haystack, $m)) {
            return $m[0];
        }
        return null;
    }

    private function inferCategory(string $sku, string $notes): string
    {
        $hay = Str::lower($sku . ' ' . $notes);
        if (str_contains($hay, 'p2027') || str_contains($hay, 'plan 2027')) {
            return 'plan_2027';
        }
        if (str_contains($hay, 'social') || str_contains($hay, 'redes') || str_contains($hay, 'weekend')) {
            return 'redes_sociales';
        }
        if (str_contains($hay, 'ads') || str_contains($hay, 'gbp') || str_contains($hay, 'pauta')) {
            return 'mercadeo';
        }
        if (str_contains($hay, 'reels') || str_contains($hay, 'video') || str_contains($hay, 'podcast') || str_contains($hay, 'evento')) {
            return 'contenido';
        }
        if (str_contains($hay, 'foto')) {
            return 'fotografia';
        }
        if (str_contains($hay, 'web') || str_contains($hay, 'hosting') || str_contains($hay, 'dominio') || str_contains($hay, 'store')) {
            return 'web';
        }
        if (str_contains($hay, 'taller') || str_contains($hay, 'workshop')) {
            return 'talleres';
        }
        if (str_contains($hay, 'audit') || str_contains($hay, 'consult')) {
            return 'consultoria';
        }
        if (str_contains($hay, 'pm-') || str_contains($hay, 'solucion') || str_contains($hay, 'automatiz')) {
            return 'soluciones';
        }
        return 'soluciones';
    }
}
