<?php

namespace App\MikelMedia\Services;

use App\Factory\ClientContactFactory;
use App\Factory\ClientFactory;
use App\Factory\InvoiceFactory;
use App\Factory\InvoiceItemFactory;
use App\MikelMedia\Models\Approval;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class PitchSealBridgeService
{
    public function __construct(
        private readonly ApprovalWorkflowService $approvalWorkflow,
        private readonly AiProposalEngineService $proposalEngine,
        private readonly PaymentPlanService $paymentPlans,
        private readonly TwentyCrmBridgeService $twentyBridge,
        private readonly TelegramNotifierService $telegram,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiUrl() !== '';
    }

    /**
     * Sync Mikel Media's live Invoice Ninja products catalog into PitchSeal /api/catalog.
     */
    public function syncCatalog(Company $company): array
    {
        $catalog = $this->proposalEngine->loadCatalog($company);
        $existingResp = $this->client()->get($this->apiUrl() . '/api/catalog', ['per_page' => 200]);
        $existingResp->throw();
        $existingItems = data_get($existingResp->json(), 'items', $existingResp->json());
        $existingBySku = collect(is_array($existingItems) ? $existingItems : [])
            ->filter(fn ($item) => !empty($item['sku']))
            ->keyBy(fn ($item) => strtoupper((string) $item['sku']));

        $created = 0;
        $updated = 0;
        foreach ($catalog as $svc) {
            $sku = strtoupper((string) ($svc['product_key'] ?? ''));
            if ($sku === '') {
                continue;
            }
            $payload = [
                'sku' => $sku,
                'name' => (string) ($svc['name'] ?? $sku),
                'category' => (string) ($svc['category'] ?? 'Mikel Media'),
                'description' => (string) ($svc['notes'] ?? ''),
                'unit_price' => (float) ($svc['price'] ?? 0),
                'billing_cycle' => (string) ($svc['billing_cycle'] ?? 'one_time'),
                'default_tax' => 0.0,
            ];
            if ($existingBySku->has($sku) && !empty($existingBySku->get($sku)['id'])) {
                $id = $existingBySku->get($sku)['id'];
                $resp = $this->client()->put($this->apiUrl() . '/api/catalog/' . urlencode((string) $id), $payload);
                if ($resp->successful()) {
                    $updated++;
                }
                continue;
            }
            $resp = $this->client()->post($this->apiUrl() . '/api/catalog', $payload);
            if ($resp->successful()) {
                $created++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    /**
     * Publish an Approval (Quote) from Mikel Hub into PitchSeal as an interactive web proposal.
     */
    public function publishApproval(Approval $approval, int $userId, bool $emailClient = false): array
    {
        $company = Company::withoutGlobalScopes()->findOrFail($approval->company_id);
        $entity = $approval->resolveEntity();
        if (!$entity) {
            throw new \RuntimeException('Associated Quote/Invoice not found.');
        }

        $client = $entity->client;
        $clientName = $client?->name ?: 'Cliente Mikel Media';
        $primaryContact = $client?->contacts()->first();
        $clientEmail = (string) ($primaryContact?->email ?: '');

        $aiRecs = is_array($approval->ai_recommendations) ? $approval->ai_recommendations : [];
        $summary = trim((string) ($aiRecs['summary'] ?? $entity->public_notes ?? 'Propuesta estratégica diseñada a medida por Mikel Media.'));
        $rationale = trim((string) ($approval->ai_rationale ?: ''));
        $paymentTemplate = (string) ($aiRecs['recommended_payment_template'] ?? '50_50');

        $depositPercent = match ($paymentTemplate) {
            '30_40_30' => 30.0,
            'monthly_3' => 33.33,
            'monthly_6' => 20.0,
            default => 50.0,
        };

        $catalogByKey = collect($this->proposalEngine->loadCatalog($company))->keyBy('product_key');
        $pricingItems = [];
        $selectedKeys = [];
        $idx = 1;

        foreach ((array) ($entity->line_items ?? []) as $li) {
            $itemArr = is_array($li) ? $li : (array) $li;
            $sku = (string) ($itemArr['product_key'] ?? "MM-ITEM-{$idx}");
            $selectedKeys[$sku] = true;
            $cat = $catalogByKey->get($sku);
            $notes = trim((string) ($itemArr['notes'] ?? ''));
            $lines = explode("\n", $notes, 2);
            $name = $cat['name'] ?? ($lines[0] ?: $sku);
            $desc = $cat['notes'] ?? ($lines[1] ?? $notes);

            $pricingItems[] = [
                'id' => "pi-{$idx}",
                'name' => $name,
                'description' => $desc,
                'unit_price' => (float) ($itemArr['cost'] ?? 0),
                'quantity' => max(1, (int) round((float) ($itemArr['quantity'] ?? 1))),
                'billing_cycle' => (string) ($cat['billing_cycle'] ?? 'one_time'),
                'optional' => false,
                'selected' => true,
                'editable_qty' => false,
                'tier_group' => null,
                'sku' => $sku,
            ];
            $idx++;
        }

        // Offer 2 high-converting optional add-ons that aren't already in the proposal
        foreach (['MM-REELS-ADDON', 'MM-FOTO-SESION', 'MM-WEB-LANDING'] as $addonKey) {
            if (isset($selectedKeys[$addonKey]) || count($pricingItems) >= 7) {
                continue;
            }
            $addon = $catalogByKey->get($addonKey);
            if (!$addon) {
                continue;
            }
            $pricingItems[] = [
                'id' => "pi-opt-{$idx}",
                'name' => $addon['name'] . ' (Add-on opcional)',
                'description' => (string) ($addon['notes'] ?? ''),
                'unit_price' => (float) ($addon['price'] ?? 0),
                'quantity' => 1,
                'billing_cycle' => (string) ($addon['billing_cycle'] ?? 'one_time'),
                'optional' => true,
                'selected' => false,
                'editable_qty' => false,
                'tier_group' => null,
                'sku' => $addonKey,
            ];
            $idx++;
        }

        $scopeBullets = collect($pricingItems)
            ->where('selected', true)
            ->map(fn ($i) => "- **{$i['name']}** (\${$i['unit_price']}): " . str_replace("\n", ' ', $i['description']))
            ->implode("\n");

        $sections = [
            [
                'id' => 'sec-summary',
                'title' => 'Resumen Ejecutivo',
                'kind' => 'narrative',
                'body' => $summary . ($rationale !== '' ? "\n\n**Por qué recomendamos este enfoque:**\n{$rationale}" : ''),
                'locked' => false,
                'position' => 0,
            ],
            [
                'id' => 'sec-scope',
                'title' => 'Alcance y Entregables',
                'kind' => 'scope',
                'body' => $scopeBullets ?: '- Servicios estratégicos y creativos de Mikel Media según conversación inicial.',
                'locked' => false,
                'position' => 1,
            ],
            [
                'id' => 'sec-process',
                'title' => 'Proceso de Trabajo y Arranque',
                'kind' => 'timeline',
                'body' => "1. **Firma electrónica y depósito inicial ({$depositPercent}%):** Activa inmediatamente tu espacio de producción.\n2. **Llamada de Kickoff (Cal.com):** Definimos accesos, calendario editorial y entregables.\n3. **Ejecución, entregas y optimización continua:** Reportes transparentes y ajustes según resultados.",
                'locked' => false,
                'position' => 2,
            ],
        ];

        $payload = [
            'title' => "Propuesta Mikel Media — {$clientName}",
            'client_name' => $clientName,
            'client_email' => $clientEmail,
            'client_company' => $clientName,
            'status' => 'sent',
            'currency' => 'USD',
            'accent_theme' => 'emerald',
            'cover_subtitle' => 'Revisa el alcance, activa add-ons opcionales y firma electrónicamente en menos de 2 minutos.',
            'valid_until' => now()->addDays(30)->format('Y-m-d'),
            'pricing_mode' => 'table',
            'discount_percent' => 0.0,
            'tax_percent' => 0.0,
            'deposit_percent' => $depositPercent,
            'onboarding_enabled' => true,
            'booking_url' => (string) config('mikel_media.pitchseal.booking_url', 'https://cal.com/mikelmartinez'),
            'terms_markdown' => "1. **Validez:** Esta propuesta es válida por **30 días calendario** desde su fecha de emisión.\n2. **Alcance y Entregables:** Los servicios incluidos corresponden exactamente a los ítems seleccionados en la tabla de precios al momento de la firma.\n3. **Pagos e IVU:** Los montos en USD no incluyen IVU aplicable. El proyecto inicia al confirmarse la firma electrónica y el depósito inicial ({$depositPercent}%).\n4. **Pauta Publicitaria:** La inversión en anuncios (Meta/Google) se paga directamente desde la cuenta del Cliente.\n5. **Contrato y Firma Híbrida:** Al firmar, aceptas el [Acuerdo Maestro de Servicios (MSA) y NDA Mutuo de Mikel Media LLC](/assets/contrato-msa-nda.html), sellado con certificado criptográfico SHA-256. Para acuerdos recurrentes o proyectos mayores, Mikel Media podrá emitir adicionalmente el paquete formal vía Documenso.",
            'sections' => $sections,
            'pricing_items' => $pricingItems,
        ];

        $resp = $this->client()->post($this->apiUrl() . '/api/proposals', $payload);
        $resp->throw();
        $created = $resp->json();

        $slug = (string) ($created['slug'] ?? '');
        $pitchsealId = (string) ($created['id'] ?? '');
        $publicUrl = $this->publicUrl() . '/p/' . $slug;

        // Approve the workflow item if not already approved
        if ($approval->status !== Approval::STATUS_APPROVED) {
            $this->approvalWorkflow->approve($approval, $userId, "Publicada en PitchSeal: {$publicUrl}", true);
        }

        // Persist PitchSeal linkage in Approval metadata & Quote private notes
        $aiRecs['pitchseal'] = [
            'id' => $pitchsealId,
            'slug' => $slug,
            'public_url' => $publicUrl,
            'published_at' => now()->toIso8601String(),
        ];
        $approval->ai_recommendations = $aiRecs;
        $approval->save();

        $entity->private_notes = trim(($entity->private_notes ?? '') . "\n[PITCHSEAL] {$publicUrl} (ID: {$pitchsealId})");
        $entity->save();

        // Optionally email the client the interactive proposal link via Resend SMTP
        $emailed = false;
        if ($emailClient && $clientEmail !== '') {
            try {
                Mail::raw(
                    "Hola {$clientName},\n\nYa tienes lista tu propuesta interactiva de Mikel Media. Puedes revisar el alcance, seleccionar add-ons opcionales y firmarla electrónicamente aquí:\n\n{$publicUrl}\n\nCualquier duda, respóndenos directo a este correo.\n\n— Mikel Media",
                    function ($m) use ($clientEmail, $clientName) {
                        $m->to($clientEmail)->subject("Tu Propuesta Interactiva — Mikel Media ({$clientName})");
                    }
                );
                $emailed = true;
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PitchSeal] Failed to email proposal link', ['error' => $e->getMessage()]);
            }
        }

        // Log activity note & move Opportunity -> PROPOSAL in TwentyCRM if configured
        if ($this->twentyBridge->isConfigured() && $clientEmail !== '') {
            try {
                $person = $this->twentyBridge->findOrCreatePerson($clientEmail, $clientName, $clientName);
                $opp = $this->twentyBridge->upsertOpportunity(
                    name: $clientName,
                    stage: 'PROPOSAL',
                    companyId: $person['companyId'] ?? null,
                    personId: $person['id'] ?? null,
                    amountUsd: (float) ($entity->amount ?? 0),
                    servicios: null,
                    proximoPaso: "Seguimiento propuesta PitchSeal ({$slug})",
                    proximoPasoFecha: now()->addDays(3)->format('Y-m-d'),
                    allowStageDowngrade: false
                );
                $this->twentyBridge->createNoteForTargets(
                    "🚀 Propuesta publicada en PitchSeal — {$clientName}",
                    "Propuesta interactiva lista para el cliente:\n- **Enlace:** {$publicUrl}\n- **PitchSeal ID:** `{$pitchsealId}`\n- **Cotización Invoice Ninja:** `{$entity->number}`",
                    $person['id'] ?? null,
                    $person['companyId'] ?? null,
                    $opp['id'] ?? null
                );
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PitchSeal] Failed to log TwentyCRM note on publish', ['error' => $e->getMessage()]);
            }
        }

        $this->telegram->send(
            "🚀 <b>Propuesta publicada en PitchSeal</b>\n<b>Cliente:</b> " . TelegramNotifierService::esc($clientName) . "\n<b>Enlace:</b> {$publicUrl}",
            [['text' => '🔗 Abrir Propuesta', 'url' => $publicUrl]]
        );

        return [
            'pitchseal_id' => $pitchsealId,
            'slug' => $slug,
            'public_url' => $publicUrl,
            'emailed' => $emailed,
        ];
    }

    /**
     * Handle outbound webhooks from PitchSeal (webhook.test, proposal.viewed, proposal.signed).
     */
    public function handleWebhook(array $payload): array
    {
        $event = (string) ($payload['event'] ?? '');
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if ($event === 'webhook.test') {
            return ['status' => 'ok', 'bridge' => 'pitchseal_to_invoiceninja'];
        }

        if ($event === 'proposal.viewed') {
            return $this->handleProposalViewed($data);
        }

        if ($event === 'proposal.signed') {
            return $this->handleProposalSigned($data);
        }

        return ['status' => 'ignored', 'event' => $event];
    }

    private function handleProposalViewed(array $data): array
    {
        $proposalId = (string) ($data['proposal_id'] ?? '');
        $slug = (string) ($data['slug'] ?? '');
        $viewerName = (string) ($data['viewer_name'] ?? 'Cliente');
        $viewerEmail = (string) ($data['viewer_email'] ?? '');

        if ($this->twentyBridge->isConfigured() && $viewerEmail !== '') {
            try {
                $person = $this->twentyBridge->findOrCreatePerson($viewerEmail, $viewerName);
                $this->twentyBridge->createNoteForTargets(
                    "👀 Propuesta vista en PitchSeal ({$slug})",
                    "{$viewerName} ({$viewerEmail}) abrió la propuesta interactiva:\n- **URL:** {$this->publicUrl()}/p/{$slug}\n- **ID:** `{$proposalId}`",
                    $person['id'] ?? null,
                    $person['companyId'] ?? null
                );
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PitchSeal] Failed to log proposal.viewed in TwentyCRM', ['error' => $e->getMessage()]);
            }
        }

        $viewUrl = $this->publicUrl() . '/p/' . $slug;
        $eViewer = TelegramNotifierService::esc($viewerName . ($viewerEmail !== '' ? " ({$viewerEmail})" : ''));
        $this->telegram->send(
            "👀 <b>Propuesta abierta en PitchSeal</b>\n<b>Visitante:</b> {$eViewer}\n<b>Propuesta:</b> <code>" . TelegramNotifierService::esc($slug) . "</code>\n<i>Buen momento para dar seguimiento.</i>",
            [['text' => '📊 Ver Analítica en PitchSeal', 'url' => $this->publicUrl() . "/app/proposals/{$proposalId}/analytics"]]
        );

        return ['status' => 'logged', 'event' => 'proposal.viewed', 'proposal_id' => $proposalId];
    }

    private function handleProposalSigned(array $data): array
    {
        $proposalId = (string) ($data['proposal_id'] ?? '');
        $certificateId = (string) ($data['certificate_id'] ?? '');
        $contentSha256 = (string) ($data['content_sha256'] ?? '');
        $signerName = (string) ($data['signer_name'] ?? 'Cliente');

        if ($proposalId === '') {
            throw new \RuntimeException('Missing proposal_id in PitchSeal proposal.signed webhook.');
        }

        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);

        // Deduplicate by certificate ID so retries never double-invoice
        if ($certificateId !== '') {
            $existing = Invoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('private_notes', 'like', "%{$certificateId}%")
                ->first();
            if ($existing) {
                return [
                    'status' => 'already_invoiced',
                    'invoice_id' => $existing->id,
                    'invoice_number' => $existing->number,
                    'certificate_id' => $certificateId,
                ];
            }
        }

        // Fetch full signed proposal from PitchSeal so we capture final selected items & add-ons
        $propResp = $this->client()->get($this->apiUrl() . "/api/proposals/{$proposalId}");
        $propResp->throw();
        $proposal = $propResp->json();

        $clientName = trim((string) ($proposal['client_company'] ?: $proposal['client_name'] ?: $signerName));
        $sig = collect($proposal['signatures'] ?? [])->last();
        $clientEmail = trim((string) ($sig['signer_email'] ?? $proposal['client_email'] ?? ''));

        // Resolve or create Invoice Ninja Client
        $client = $this->resolveOrCreateInvoiceNinjaClient($company, $userId, $clientName, $clientEmail);

        // Build final signed line items (only items selected === true)
        $lineItems = [];
        $subtotal = 0.0;
        $sort = 0;
        foreach ((array) ($proposal['pricing_items'] ?? []) as $pi) {
            if (!($pi['selected'] ?? true)) {
                continue;
            }
            $qty = max(1, (float) ($pi['quantity'] ?? 1));
            $cost = (float) ($pi['unit_price'] ?? 0);
            $lineTotal = round($qty * $cost, 2);
            $subtotal += $lineTotal;

            $item = InvoiceItemFactory::create();
            $item->product_key = (string) ($pi['sku'] ?: ('MM-' . ($sort + 1)));
            $item->notes = trim(($pi['name'] ?? '') . "\n" . ($pi['description'] ?? ''));
            $item->quantity = $qty;
            $item->cost = $cost;
            $item->net_cost = $cost;
            $item->line_total = $lineTotal;
            $item->gross_line_total = $lineTotal;
            $item->sort_id = $sort++;
            $item->type_id = '2';
            $lineItems[] = $item;
        }

        $grandTotal = round((float) data_get($proposal, 'totals.grand_total', $subtotal), 2);
        $depositPercent = (float) ($proposal['deposit_percent'] ?? 50.0);
        $slug = (string) ($proposal['slug'] ?? $data['slug'] ?? '');
        $publicUrl = $this->publicUrl() . '/p/' . $slug;

        $invoice = InvoiceFactory::create($company->id, $userId);
        $invoice->client_id = $client->id;
        $invoice->number = 'MM-PS-' . now()->format('Ymd') . '-' . strtoupper(substr(md5($proposalId . $certificateId), 0, 4));
        $invoice->date = now()->format('Y-m-d');
        $invoice->due_date = now()->addDays(15)->format('Y-m-d');
        $invoice->line_items = $lineItems;
        $invoice->amount = $grandTotal;
        $invoice->balance = 0;
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->public_notes = "Factura generada automáticamente tras firma electrónica en PitchSeal.\nCertificado SHA-256: {$certificateId}\nPropuesta firmada: {$publicUrl}";
        $invoice->private_notes = "[PITCHSEAL_SIGNED] proposal_id={$proposalId} cert={$certificateId} sha256={$contentSha256} signer={$signerName} ({$clientEmail})";
        $invoice->save();

        // Create native Invoice Ninja invitations, update ledger/client balance, and mark Sent
        $invoice = $invoice->service()
            ->createInvitations()
            ->markSent(false)
            ->save();

        // Automatically attach a Payment Plan matching the proposal's deposit percentage
        $planTemplate = null;
        if ($grandTotal > 0 && $depositPercent > 0 && $depositPercent < 100) {
            $planTemplate = $depositPercent >= 45 ? '50_50' : '30_40_30';
            try {
                $this->paymentPlans->createForInvoice($invoice, $planTemplate, now()->format('Y-m-d'));
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PitchSeal] Failed to attach payment plan', ['error' => $e->getMessage()]);
            }
        }

        $invoice = $invoice->fresh('invitations');
        $invitation = $invoice->invitations->first();
        $invoiceViewUrl = $invitation?->getLink() ?: url('/client/login');
        $directPayUrl = $invitation?->getPaymentLink() ?: $invoiceViewUrl;

        // Notify client via Resend SMTP with 1-click Invoice Ninja + Stripe payment link
        $emailedClient = false;
        if ($clientEmail !== '' && config('mikel_media.pitchseal.auto_send_invoice', true)) {
            try {
                $depositDue = round((float) data_get($proposal, 'totals.deposit_due', $grandTotal * ($depositPercent / 100)), 2);
                $eSignerHtml = e($signerName);
                $eCertHtml = e($certificateId);
                $eInvNumHtml = e($invoice->number);
                $totalFmt = number_format($grandTotal, 2);
                $depositRow = ($depositDue > 0 && $depositDue < $grandTotal)
                    ? "<p style=\"margin:6px 0 0;color:#4ebfbf;font-weight:700;\">Depósito inicial a pagar ahora: \$" . number_format($depositDue, 2) . " USD</p>"
                    : '';

                $html = <<<HTML
<!doctype html>
<html lang="es">
<body style="margin:0;padding:24px;background:#080f1d;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#f1f5f9;">
  <div style="max-width:600px;margin:0 auto;background:#0f1a2e;border:1px solid rgba(114,152,200,0.25);border-radius:14px;overflow:hidden;">
    <div style="padding:24px 28px;border-bottom:2px solid #4ebfbf;background:#080f1d;">
      <div style="font-size:12px;letter-spacing:0.14em;text-transform:uppercase;color:#4ebfbf;font-weight:700;">Mikel Media LLC · Facturación</div>
      <h1 style="margin:6px 0 0;font-size:22px;color:#ffffff;">¡Gracias por firmar tu propuesta, {$eSignerHtml}!</h1>
    </div>
    <div style="padding:26px 28px;line-height:1.6;color:#e2e8f0;">
      <p style="margin:0 0 16px;">Tu propuesta quedó sellada electrónicamente y ya generamos tu factura oficial en nuestro portal de clientes.</p>
      <div style="background:#080f1d;border:1px solid rgba(114,152,200,0.22);border-radius:10px;padding:16px 18px;margin:0 0 22px;">
        <p style="margin:0;"><strong>Factura:</strong> {$eInvNumHtml}</p>
        <p style="margin:6px 0 0;"><strong>Total del acuerdo:</strong> \${$totalFmt} USD</p>
        {$depositRow}
        <p style="margin:6px 0 0;font-size:13px;color:#94a3b8;"><strong>Certificado SHA-256:</strong> {$eCertHtml}</p>
      </div>
      <div style="margin:0 0 22px;">
        <a href="{$directPayUrl}" style="display:inline-block;background:#4ebfbf;color:#041218;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:8px;margin-right:10px;margin-bottom:10px;">Pagar Factura Ahora</a>
        <a href="{$invoiceViewUrl}" style="display:inline-block;background:#16243d;color:#f1f5f9;border:1px solid rgba(114,152,200,0.35);text-decoration:none;font-weight:600;padding:12px 18px;border-radius:8px;margin-bottom:10px;">Ver Factura y Portal</a>
      </div>
      <p style="margin:0 0 10px;font-size:14px;color:#94a3b8;">También puedes consultar tu propuesta firmada en cualquier momento aquí:<br><a href="{$publicUrl}" style="color:#4ebfbf;">{$publicUrl}</a></p>
      <p style="margin:18px 0 0;font-size:13px;color:#94a3b8;">¿Prefieres pagar por transferencia bancaria o ATH Móvil Business? Responde a este correo o escribe a <a href="mailto:billing@mikel.media" style="color:#4ebfbf;">billing@mikel.media</a>.</p>
    </div>
  </div>
</body>
</html>
HTML;

                Mail::html($html, function ($m) use ($clientEmail, $invoice) {
                    $m->to($clientEmail)->subject("✅ Propuesta Firmada & Factura {$invoice->number} — Mikel Media");
                });
                $emailedClient = true;
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PitchSeal] Failed to send signed invoice email', ['error' => $e->getMessage()]);
            }
        }

        // Log signed proposal + certificate + invoice into TwentyCRM & update Opportunity amount/next step
        $twentyNoteId = null;
        if ($this->twentyBridge->isConfigured()) {
            try {
                $person = $clientEmail !== ''
                    ? $this->twentyBridge->findOrCreatePerson($clientEmail, $signerName, $clientName)
                    : null;
                $companyId = $person['companyId'] ?? $this->twentyBridge->findOrCreateCompany($clientName);
                $opp = $this->twentyBridge->upsertOpportunity(
                    name: $clientName,
                    stage: 'PROPOSAL',
                    companyId: $companyId,
                    personId: $person['id'] ?? null,
                    amountUsd: $grandTotal,
                    servicios: null,
                    proximoPaso: "Propuesta firmada · Pendiente pago depósito ({$invoice->number})",
                    proximoPasoFecha: now()->addDays(2)->format('Y-m-d'),
                    allowStageDowngrade: false
                );
                $note = $this->twentyBridge->createNoteForTargets(
                    "✅ Propuesta Firmada — {$clientName} (\${$grandTotal})",
                    "### Propuesta Firmada Electrónicamente (PitchSeal)\n- **Firmante:** {$signerName}" . ($clientEmail !== '' ? " ({$clientEmail})" : '') . "\n- **Total final firmado:** \$" . number_format($grandTotal, 2) . " USD\n- **Factura Invoice Ninja:** `{$invoice->number}`" . ($planTemplate ? " (Plan `{$planTemplate}`)" : '') . "\n- **Certificado SHA-256:** `{$certificateId}`\n- **Hash:** `{$contentSha256}`\n- **Propuesta:** {$publicUrl}",
                    $person['id'] ?? null,
                    $companyId,
                    $opp['id'] ?? null
                );
                $twentyNoteId = $note['id'] ?? null;
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PitchSeal] Failed to log signed note in TwentyCRM', ['error' => $e->getMessage()]);
            }
        }

        $eClient = TelegramNotifierService::esc($clientName);
        $eSigner = TelegramNotifierService::esc($signerName);
        $amtStr = number_format($grandTotal, 2);
        $planLine = $planTemplate ? "\n<b>Plan de Pago:</b> <code>{$planTemplate}</code>" : '';
        $this->telegram->send(
            "✍️ <b>¡PROPUESTA FIRMADA EN PITCHSEAL!</b>\n<b>Cliente:</b> {$eClient}\n<b>Firmante:</b> {$eSigner}\n<b>Total firmado:</b> \${$amtStr} USD\n<b>Factura creada:</b> <code>{$invoice->number}</code>{$planLine}\n<b>Certificado SHA-256:</b> <code>" . TelegramNotifierService::esc($certificateId) . "</code>",
            [
                ['text' => '📄 Propuesta Firmada', 'url' => $publicUrl],
                ['text' => '💳 Ver Factura', 'url' => $invoiceViewUrl],
            ]
        );

        return [
            'status' => 'invoiced',
            'proposal_id' => $proposalId,
            'certificate_id' => $certificateId,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->number,
            'invoice_url' => $invoiceViewUrl,
            'payment_url' => $directPayUrl,
            'amount' => $grandTotal,
            'payment_plan' => $planTemplate,
            'emailed_client' => $emailedClient,
            'twenty_note_id' => $twentyNoteId,
        ];
    }

    private function resolveOrCreateInvoiceNinjaClient(Company $company, int $userId, string $name, string $email): Client
    {
        if ($email !== '') {
            $existing = Client::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('is_deleted', false)
                ->whereHas('contacts', fn ($q) => $q->where('email', $email))
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $byName = Client::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_deleted', false)
            ->where('name', $name)
            ->first();
        if ($byName) {
            return $byName;
        }

        $client = ClientFactory::create($company->id, $userId);
        $client->name = $name;
        $client->save();

        if ($email !== '') {
            $parts = preg_split('/\s+/', trim($name), 2) ?: [$name];
            $contact = ClientContactFactory::create($company->id, $userId);
            $contact->client_id = $client->id;
            $contact->first_name = $parts[0] ?: 'Cliente';
            $contact->last_name = $parts[1] ?? '';
            $contact->email = $email;
            $contact->is_primary = true;
            $contact->send_email = true;
            $contact->save();
        }

        return $client->fresh('contacts');
    }

    private function client()
    {
        return Http::timeout(20)->acceptJson()->withHeaders(['User-Agent' => 'MikelMedia-PitchSealBridge/1.0']);
    }

    private function apiUrl(): string
    {
        return rtrim((string) config('mikel_media.pitchseal.api_url', ''), '/');
    }

    private function publicUrl(): string
    {
        return rtrim((string) config('mikel_media.pitchseal.public_url', 'https://proposals.mikel.media'), '/');
    }
}
