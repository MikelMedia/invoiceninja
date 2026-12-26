<?php

namespace App\MikelMedia\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TwentyCrmBridgeService
{
    private const OWNER_EMAILS = [
        'mikel@mikel.media',
        'mikelmediallc@gmail.com',
        'mikel@professionalchameleon.com',
    ];

    /** Verified TwentyCRM Opportunity stage enum values */
    public const VALID_STAGES = ['NEW', 'SCREENING', 'MEETING', 'PROPOSAL', 'CUSTOMER', 'LOST'];

    /** Verified TwentyCRM Company & Opportunity `servicios` multi-select enum values */
    public const VALID_SERVICIOS = ['REDES', 'ANUNCIOS', 'CONSULTORIA', 'TALLER', 'PODCAST', 'WEB'];

    /** Verified TwentyCRM Company `tipoCliente` select enum values */
    public const VALID_TIPO_CLIENTE = ['NEGOCIO_LOCAL', 'CONSULTORIA_AI', 'ORGANIZACION', 'PODCAST', 'PROYECTO_WEB'];

    public function __construct(
        private readonly TelegramNotifierService $telegram,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiUrl() !== '' && $this->apiKey() !== '';
    }

    /**
     * Classify a Cal.com event title/slug into discovery | kickoff | exit.
     */
    public function classifyCalcomEvent(string $eventTitle, string $eventSlug = ''): string
    {
        $haystack = Str::lower(Str::ascii($eventTitle . ' ' . $eventSlug));

        if (preg_match('/\b(kick[\s\-]?off|arranque|onboarding|inicio de proyecto)\b/i', $haystack)) {
            return 'kickoff';
        }

        if (preg_match('/\b(exit|offboarding|cierre de proyecto|retrospectiva|entrega final|renovacion|case study)\b/i', $haystack)) {
            return 'exit';
        }

        return 'discovery';
    }

    /**
     * Handle Cal.com webhooks (PING, BOOKING_CREATED, BOOKING_RESCHEDULED, BOOKING_CANCELLED).
     * Creates/updates Person, Company, Opportunity (stage & next step), linked Note, and Telegram alert.
     */
    public function handleCalcomWebhook(array $payload): array
    {
        $event = strtoupper((string) ($payload['triggerEvent'] ?? ''));

        if ($event === 'PING') {
            return ['status' => 'pong', 'bridge' => 'calcom_to_twenty'];
        }

        if (!in_array($event, ['BOOKING_CREATED', 'BOOKING_RESCHEDULED', 'BOOKING_CANCELLED'], true)) {
            return ['status' => 'ignored', 'reason' => "Unsupported Cal.com event: {$event}"];
        }

        if (!$this->isConfigured()) {
            throw new \RuntimeException('TwentyCRM API credentials are not configured (MIKEL_TWENTY_API_KEY).');
        }

        $data = is_array($payload['payload'] ?? null) ? $payload['payload'] : $payload;
        $attendees = is_array($data['attendees'] ?? null) ? $data['attendees'] : [];
        $attendee = $this->pickExternalAttendee($attendees);

        $responses = is_array($data['responses'] ?? null) ? $data['responses'] : [];
        $email = $attendee['email']
            ?? $this->extractResponseValue($responses, ['email', 'correo'])
            ?? '';
        $name = $attendee['name']
            ?? $this->extractResponseValue($responses, ['name', 'nombre'])
            ?? 'Prospecto Cal.com';
        $companyName = $this->extractResponseValue($responses, ['company', 'empresa', 'business', 'negocio', 'organization']);

        $person = null;
        if ($email !== '') {
            $person = $this->findOrCreatePerson($email, $name, $companyName);
        }

        $eventTitle = (string) ($data['title'] ?? $data['eventTitle'] ?? 'Reunión Cal.com');
        $eventSlug = (string) ($data['type'] ?? $data['eventTypeSlug'] ?? '');
        $meetingKind = $this->classifyCalcomEvent($eventTitle, $eventSlug);

        $startTime = (string) ($data['startTime'] ?? '');
        $endTime = (string) ($data['endTime'] ?? '');
        $startDateOnly = $this->extractDateOnly($startTime);
        $uid = (string) ($data['uid'] ?? $data['bookingId'] ?? '');
        $location = (string) (
            data_get($data, 'metadata.videoCallUrl')
            ?? data_get($data, 'videoCallData.url')
            ?? $data['location']
            ?? ''
        );
        $notes = (string) ($data['additionalNotes'] ?? $this->extractResponseValue($responses, ['notes', 'notas', 'message', 'mensaje']) ?? '');

        $prefix = match ($event) {
            'BOOKING_RESCHEDULED' => '🔄 Reprogramada',
            'BOOKING_CANCELLED' => '❌ Cancelada',
            default => match ($meetingKind) {
                'kickoff' => '🚀 Kick-Off',
                'exit' => '🏁 Exit Interview',
                default => '📅 Reunión Cal.com',
            },
        };

        // Sync Opportunity in TwentyCRM so every Cal.com meeting is tracked in the pipeline
        $opportunity = null;
        try {
            $oppName = $companyName ?: $name;
            $desiredStage = match ($meetingKind) {
                'kickoff', 'exit' => 'CUSTOMER',
                default => 'MEETING',
            };
            $nextStep = match ($event) {
                'BOOKING_CANCELLED' => "Cita cancelada ({$eventTitle}) — reagendar",
                default => match ($meetingKind) {
                    'kickoff' => 'Kick-Off: definir fecha de comienzo (deadline) y accesos',
                    'exit' => 'Exit Interview: Case Study, Google Review y renovación',
                    default => "Reunión: {$eventTitle}",
                },
            };

            $opportunity = $this->upsertOpportunity(
                name: $oppName,
                stage: $desiredStage,
                companyId: $person['companyId'] ?? null,
                personId: $person['id'] ?? null,
                amountUsd: null,
                servicios: null,
                proximoPaso: $nextStep,
                proximoPasoFecha: $startDateOnly,
                allowStageDowngrade: false
            );
        } catch (\Throwable $e) {
            Log::warning('[MikelMedia TwentyBridge] Failed to upsert Opportunity from Cal.com', [
                'error' => $e->getMessage(),
                'email' => $email,
            ]);
        }

        $noteTitle = trim("{$prefix}: {$eventTitle} — {$name}");

        $lines = [
            "### {$prefix} — {$eventTitle}",
            "- **Tipo de cita:** `{$meetingKind}`",
            "- **Cliente:** {$name}" . ($email !== '' ? " ({$email})" : ''),
        ];
        if ($companyName) {
            $lines[] = "- **Empresa:** {$companyName}";
        }
        if ($startTime !== '') {
            $lines[] = "- **Inicio:** {$startTime}" . ($endTime !== '' ? " → {$endTime}" : '');
        }
        if ($location !== '') {
            $lines[] = "- **Enlace / Lugar:** {$location}";
        }
        if ($uid !== '') {
            $lines[] = "- **Cal.com UID:** `{$uid}`";
        }
        if ($notes !== '') {
            $lines[] = "\n**Notas del prospecto:**\n{$notes}";
        }

        if ($meetingKind === 'kickoff' && $event !== 'BOOKING_CANCELLED') {
            $lines[] = "\n**Checklist de Kick-Off:**\n- [ ] Definir **Fecha de Comienzo (Deadline)** oficial\n- [ ] Recibir accesos (redes, Meta Business Manager, web/hosting, logos)\n- [ ] Confirmar persona que aprueba en Review / Milestones\n- [ ] Alinear calendario de entregas y revisiones";
        } elseif ($meetingKind === 'exit' && $event !== 'BOOKING_CANCELLED') {
            $lines[] = "\n**Checklist de Exit Interview:**\n- [ ] Recoger feedback y resultados medibles para el **Case Study**\n- [ ] Pedir permiso para publicar logo/resultados\n- [ ] Enviar enlace para **Google Review / Testimonio**\n- [ ] Confirmar si renueva, pasa a retainer o Fase 2 (o programar seguimiento a 60 días)";
        }

        $extraAnswers = [];
        foreach ($responses as $key => $val) {
            if (in_array(strtolower((string) $key), ['name', 'email', 'notes', 'guests', 'location', 'reschedulereason'], true)) {
                continue;
            }
            $textVal = is_array($val) ? ($val['value'] ?? '') : $val;
            if (is_array($textVal)) {
                $textVal = implode(', ', array_filter(array_map('strval', $textVal)));
            }
            $textVal = trim((string) $textVal);
            if ($textVal !== '') {
                $label = is_array($val) && !empty($val['label']) ? (string) $val['label'] : (string) $key;
                $extraAnswers[] = "- **{$label}:** {$textVal}";
            }
        }
        if (!empty($extraAnswers)) {
            $lines[] = "\n**Respuestas del formulario:**\n" . implode("\n", $extraAnswers);
        }

        $markdown = implode("\n", $lines);
        $note = $this->createNoteForTargets(
            $noteTitle,
            $markdown,
            $person['id'] ?? null,
            $person['companyId'] ?? null,
            $opportunity['id'] ?? null
        );

        $eName = TelegramNotifierService::esc($name);
        $eTitle = TelegramNotifierService::esc($eventTitle);
        $eStart = TelegramNotifierService::esc($startTime ?: 'Por confirmar');
        $eMail = $email !== '' ? ' (' . TelegramNotifierService::esc($email) . ')' : '';
        $stageLine = !empty($opportunity['stage']) ? "\n<b>Pipeline TwentyCRM:</b> <code>" . TelegramNotifierService::esc((string) $opportunity['stage']) . '</code>' : '';
        $this->telegram->send(
            "{$prefix}\n<b>Evento:</b> {$eTitle}\n<b>Cliente:</b> {$eName}{$eMail}\n<b>Fecha:</b> <code>{$eStart}</code>{$stageLine}\n<i>Guardado automáticamente en TwentyCRM.</i>",
            [['text' => '📋 Abrir TwentyCRM', 'url' => 'https://twenty.professionalchameleon.com']]
        );

        return [
            'status' => 'synced',
            'event' => $event,
            'meeting_kind' => $meetingKind,
            'person' => $person,
            'opportunity' => $opportunity,
            'note_id' => $note['id'] ?? null,
            'linked' => $note['linked'] ?? false,
        ];
    }

    /**
     * Handle Yogurt meeting notes pushed from the Mac sync script.
     */
    public function handleYogurtSync(array $payload): array
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('TwentyCRM API credentials are not configured (MIKEL_TWENTY_API_KEY).');
        }

        $meetingId = (string) ($payload['meeting_id'] ?? '');
        $title = trim((string) ($payload['title'] ?? 'Reunión Yogurt'));
        $yogurtLink = (string) ($payload['yogurt_link'] ?? ($meetingId !== '' ? "yogurt://meeting/{$meetingId}" : ''));
        $startedAt = (string) ($payload['started_at'] ?? '');
        $summary = trim((string) ($payload['summary'] ?? ''));
        $myNotes = trim((string) ($payload['my_notes'] ?? ''));
        $transcriptExcerpt = trim((string) ($payload['transcript_excerpt'] ?? ''));
        $folders = is_array($payload['folders'] ?? null) ? $payload['folders'] : [];
        $attendees = is_array($payload['attendees'] ?? null) ? $payload['attendees'] : [];
        $triggerProposal = (bool) ($payload['trigger_proposal'] ?? false);

        $externalAttendee = $this->pickExternalAttendee($attendees);
        $person = null;
        if ($externalAttendee && !empty($externalAttendee['email'])) {
            $person = $this->findOrCreatePerson(
                (string) $externalAttendee['email'],
                (string) ($externalAttendee['name'] ?: $externalAttendee['email'])
            );
        }

        $hasPropuestaFolder = collect($folders)->contains(fn ($f) => Str::contains(Str::lower((string) $f), ['propuesta', 'proposal', 'cotiza']));
        $shouldTagPropuesta = $triggerProposal || $hasPropuestaFolder;

        $noteTitle = $title;
        if ($shouldTagPropuesta && !preg_match('/(#propuesta|\bpropuesta\b)/iu', $noteTitle)) {
            $noteTitle .= ' #propuesta';
        }

        $attendeeList = collect($attendees)
            ->map(function ($a) {
                $n = trim((string) ($a['name'] ?? ''));
                $e = trim((string) ($a['email'] ?? ''));
                return $n !== '' && $e !== '' ? "{$n} ({$e})" : ($n ?: $e);
            })
            ->filter()
            ->implode(', ');

        $lines = ["### 🎙️ Notas de Reunión (Yogurt)"];
        if ($startedAt !== '') {
            $lines[] = "- **Fecha:** {$startedAt}";
        }
        if ($attendeeList !== '') {
            $lines[] = "- **Participantes:** {$attendeeList}";
        }
        if (!empty($folders)) {
            $lines[] = '- **Carpetas Yogurt:** ' . implode(', ', array_map('strval', $folders));
        }
        if ($yogurtLink !== '') {
            $lines[] = "- **Abrir en Yogurt:** `{$yogurtLink}`";
        }
        if ($summary !== '') {
            $lines[] = "\n#### Resumen\n{$summary}";
        }
        if ($myNotes !== '') {
            $lines[] = "\n#### Notas Personales\n{$myNotes}";
        }
        if ($transcriptExcerpt !== '') {
            $lines[] = "\n#### Extracto de Transcripción\n{$transcriptExcerpt}";
        }
        if ($shouldTagPropuesta && !preg_match('/(#propuesta|\bpropuesta\b)/iu', implode("\n", $lines))) {
            $lines[] = "\n#propuesta";
        }

        $opportunity = $person
            ? $this->findLatestOpportunity($person['companyId'] ?? null, $person['id'] ?? null)
            : null;

        $markdown = implode("\n", $lines);
        $note = $this->createNoteForTargets(
            $noteTitle,
            $markdown,
            $person['id'] ?? null,
            $person['companyId'] ?? null,
            $opportunity['id'] ?? null
        );

        $eTitle = TelegramNotifierService::esc($title);
        $tagHint = $shouldTagPropuesta
            ? "\n⚡ <b>Modo #propuesta activo</b> — OmniRoute está armando la cotización..."
            : "\n📁 Archivada en TwentyCRM (sin disparar propuesta).";
        $this->telegram->send(
            "🎙️ <b>Notas subidas desde Yogurt</b>\n<b>Reunión:</b> {$eTitle}{$tagHint}"
        );

        return [
            'status' => 'synced',
            'meeting_id' => $meetingId,
            'person' => $person,
            'opportunity' => $opportunity,
            'note_id' => $note['id'] ?? null,
            'linked' => $note['linked'] ?? false,
            'proposal_tagged' => $shouldTagPropuesta,
        ];
    }

    /**
     * Record a received payment in TwentyCRM (Operations & Finance ledger):
     * - Ensures Person & Company exist
     * - Updates Company profile (tipoCliente, servicios, mensualidad)
     * - Moves/creates Opportunity -> CUSTOMER with contract value & next step
     * - Writes a detailed Payment Note linked to Person, Company, and Opportunity
     */
    public function recordPaymentInCrm(array $data): array
    {
        if (!$this->isConfigured()) {
            return ['status' => 'skipped', 'reason' => 'TwentyCRM not configured'];
        }

        $clientName = trim((string) ($data['client_name'] ?? 'Cliente Mikel Media'));
        $contactName = trim((string) ($data['contact_name'] ?? $clientName));
        $contactEmail = strtolower(trim((string) ($data['contact_email'] ?? '')));
        $amountPaid = round((float) ($data['amount_paid'] ?? 0), 2);
        $invoiceNumber = (string) ($data['invoice_number'] ?? '');
        $invoiceTotal = round((float) ($data['invoice_total'] ?? $amountPaid), 2);
        $remainingBalance = round((float) ($data['remaining_balance'] ?? 0), 2);
        $paymentRef = trim((string) ($data['payment_reference'] ?? ''));
        $paidAt = (string) ($data['paid_at'] ?? now()->toIso8601String());
        $servicios = $this->sanitizeServicios((array) ($data['servicios'] ?? []));
        $tipoCliente = $this->sanitizeTipoCliente($data['tipo_cliente'] ?? null);
        $mensualidad = isset($data['mensualidad']) ? round((float) $data['mensualidad'], 2) : null;
        $trackSummary = (string) ($data['track_summary'] ?? '');
        $itemsSummary = (string) ($data['items_summary'] ?? '');
        $isFirstPayment = (bool) ($data['is_first_payment'] ?? true);

        $companyId = $this->findOrCreateCompany($clientName);
        $person = null;
        if ($contactEmail !== '') {
            $person = $this->findOrCreatePerson($contactEmail, $contactName, $clientName);
            if (!empty($person['companyId'])) {
                $companyId = (string) $person['companyId'];
            }
        }

        // Update Company profile (tipoCliente, servicios, mensualidad)
        if ($companyId) {
            $this->updateCompanyProfile($companyId, $tipoCliente, $servicios, $mensualidad);
        }

        // Move or create Opportunity as CUSTOMER
        $nextStep = $isFirstPayment
            ? 'Kick-Off: confirmar fecha de comienzo (deadline) y accesos'
            : ($remainingBalance > 0
                ? 'Seguimiento operativo · Balance pendiente: $' . number_format($remainingBalance, 2)
                : 'Cliente al día · Revisión mensual / entregables');

        $opportunity = $this->upsertOpportunity(
            name: $clientName,
            stage: 'CUSTOMER',
            companyId: $companyId,
            personId: $person['id'] ?? null,
            amountUsd: $invoiceTotal > 0 ? $invoiceTotal : $amountPaid,
            servicios: $servicios,
            proximoPaso: $nextStep,
            proximoPasoFecha: now()->addDays($isFirstPayment ? 2 : 30)->format('Y-m-d'),
            allowStageDowngrade: false
        );

        $paidFmt = number_format($amountPaid, 2);
        $totalFmt = number_format($invoiceTotal, 2);
        $balFmt = number_format($remainingBalance, 2);

        $lines = [
            "### 💰 Pago Recibido — \${$paidFmt} USD",
            "- **Cliente:** {$clientName}" . ($contactEmail !== '' ? " ({$contactEmail})" : ''),
            "- **Fecha de pago:** {$paidAt}",
        ];
        if ($invoiceNumber !== '') {
            $lines[] = "- **Factura Invoice Ninja:** `{$invoiceNumber}` (Total: \${$totalFmt} USD | Balance pendiente: \${$balFmt} USD)";
        }
        if ($paymentRef !== '') {
            $lines[] = "- **Referencia / Transacción:** `{$paymentRef}`";
        }
        if (!empty($servicios)) {
            $lines[] = '- **Servicios CRM:** ' . implode(', ', $servicios);
        }
        if ($mensualidad !== null && $mensualidad > 0) {
            $lines[] = '- **Mensualidad activa:** $' . number_format($mensualidad, 2) . ' USD/mes';
        }
        if ($trackSummary !== '') {
            $lines[] = "- **Carril de ejecución:** {$trackSummary}";
        }
        if ($itemsSummary !== '') {
            $lines[] = "\n**Detalle facturado:**\n{$itemsSummary}";
        }

        $noteTitle = trim("💰 Pago recibido — {$clientName} (\${$paidFmt})" . ($invoiceNumber !== '' ? " · {$invoiceNumber}" : ''));
        $note = $this->createNoteForTargets(
            $noteTitle,
            implode("\n", $lines),
            $person['id'] ?? null,
            $companyId,
            $opportunity['id'] ?? null
        );

        return [
            'status' => 'synced',
            'company_id' => $companyId,
            'person_id' => $person['id'] ?? null,
            'opportunity_id' => $opportunity['id'] ?? null,
            'note_id' => $note['id'] ?? null,
        ];
    }

    /**
     * Find the most recent Opportunity linked to a Company or Person.
     */
    public function findLatestOpportunity(?string $companyId, ?string $personId = null): ?array
    {
        $filters = [];
        if ($companyId) {
            $filters[] = "companyId[eq]:{$companyId}";
        }
        if ($personId) {
            $filters[] = "pointOfContactId[eq]:{$personId}";
        }

        foreach ($filters as $filter) {
            $resp = $this->client()->get($this->apiUrl() . '/rest/opportunities', [
                'filter' => $filter,
                'limit' => 5,
            ]);
            if (!$resp->successful()) {
                continue;
            }
            $opps = data_get($resp->json(), 'data.opportunities', []);
            if (!is_array($opps) || empty($opps)) {
                continue;
            }
            // Prefer non-LOST opportunities if available
            $active = collect($opps)->first(fn ($o) => strtoupper((string) ($o['stage'] ?? '')) !== 'LOST');
            $chosen = is_array($active) ? $active : $opps[0];
            if (!empty($chosen['id'])) {
                return [
                    'id' => (string) $chosen['id'],
                    'name' => (string) ($chosen['name'] ?? ''),
                    'stage' => strtoupper((string) ($chosen['stage'] ?? 'NEW')),
                    'companyId' => $chosen['companyId'] ?? null,
                    'pointOfContactId' => $chosen['pointOfContactId'] ?? null,
                ];
            }
        }

        return null;
    }

    /**
     * Upsert an Opportunity in TwentyCRM with safe stage progression.
     */
    public function upsertOpportunity(
        string $name,
        string $stage,
        ?string $companyId = null,
        ?string $personId = null,
        ?float $amountUsd = null,
        ?array $servicios = null,
        ?string $proximoPaso = null,
        ?string $proximoPasoFecha = null,
        bool $allowStageDowngrade = false,
    ): ?array {
        $stage = strtoupper(trim($stage));
        if (!in_array($stage, self::VALID_STAGES, true)) {
            $stage = 'NEW';
        }

        $stageOrder = [
            'NEW' => 1,
            'SCREENING' => 2,
            'MEETING' => 3,
            'PROPOSAL' => 4,
            'CUSTOMER' => 5,
            'LOST' => 0,
        ];

        $existing = $this->findLatestOpportunity($companyId, $personId);
        $cleanServicios = $servicios !== null ? $this->sanitizeServicios($servicios) : [];

        if ($existing) {
            $currentStage = strtoupper((string) ($existing['stage'] ?? 'NEW'));
            $finalStage = $stage;
            if (!$allowStageDowngrade && ($stageOrder[$currentStage] ?? 0) > ($stageOrder[$stage] ?? 0)) {
                $finalStage = $currentStage;
            }

            $patch = ['stage' => $finalStage];
            if ($amountUsd !== null && $amountUsd > 0) {
                $patch['amount'] = [
                    'amountMicros' => (int) round($amountUsd * 1_000_000),
                    'currencyCode' => 'USD',
                ];
            }
            if (!empty($cleanServicios)) {
                $patch['servicios'] = $cleanServicios;
            }
            if ($proximoPaso !== null && trim($proximoPaso) !== '') {
                $patch['proximoPaso'] = Str::limit(trim($proximoPaso), 240, '');
            }
            if ($proximoPasoFecha !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $proximoPasoFecha)) {
                $patch['proximoPasoFecha'] = $proximoPasoFecha;
            }
            if ($finalStage === 'CUSTOMER') {
                $patch['closeDate'] = now()->toIso8601String();
            }

            $resp = $this->client()->patch($this->apiUrl() . '/rest/opportunities/' . urlencode($existing['id']), $patch);
            if ($resp->successful()) {
                return [
                    'id' => $existing['id'],
                    'stage' => $finalStage,
                    'created' => false,
                ];
            }

            Log::warning('[MikelMedia TwentyBridge] Failed to patch Opportunity', [
                'opportunity_id' => $existing['id'],
                'status' => $resp->status(),
                'body' => substr($resp->body(), 0, 300),
            ]);

            return [
                'id' => $existing['id'],
                'stage' => $currentStage,
                'created' => false,
            ];
        }

        return $this->createOpportunity(
            name: $name,
            stage: $stage,
            companyId: $companyId,
            personId: $personId,
            amountUsd: $amountUsd,
            servicios: $cleanServicios,
            proximoPaso: $proximoPaso,
            proximoPasoFecha: $proximoPasoFecha
        );
    }

    /**
     * Always create a brand new Opportunity in TwentyCRM (e.g. Renewal or Phase 2 upsell).
     */
    public function createOpportunity(
        string $name,
        string $stage,
        ?string $companyId = null,
        ?string $personId = null,
        ?float $amountUsd = null,
        ?array $servicios = null,
        ?string $proximoPaso = null,
        ?string $proximoPasoFecha = null,
    ): ?array {
        $stage = strtoupper(trim($stage));
        if (!in_array($stage, self::VALID_STAGES, true)) {
            $stage = 'NEW';
        }
        $cleanServicios = $servicios !== null ? $this->sanitizeServicios($servicios) : [];

        $body = [
            'name' => Str::limit(trim($name) ?: 'Oportunidad Mikel Media', 180, ''),
            'stage' => $stage,
        ];
        if ($companyId) {
            $body['companyId'] = $companyId;
        }
        if ($personId) {
            $body['pointOfContactId'] = $personId;
        }
        if ($amountUsd !== null && $amountUsd > 0) {
            $body['amount'] = [
                'amountMicros' => (int) round($amountUsd * 1_000_000),
                'currencyCode' => 'USD',
            ];
        }
        if (!empty($cleanServicios)) {
            $body['servicios'] = $cleanServicios;
        }
        if ($proximoPaso !== null && trim($proximoPaso) !== '') {
            $body['proximoPaso'] = Str::limit(trim($proximoPaso), 240, '');
        }
        if ($proximoPasoFecha !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $proximoPasoFecha)) {
            $body['proximoPasoFecha'] = $proximoPasoFecha;
        }
        if ($stage === 'CUSTOMER') {
            $body['closeDate'] = now()->toIso8601String();
        }

        $createResp = $this->client()->post($this->apiUrl() . '/rest/opportunities', $body);
        if (!$createResp->successful()) {
            Log::warning('[MikelMedia TwentyBridge] Failed to create Opportunity', [
                'status' => $createResp->status(),
                'body' => substr($createResp->body(), 0, 300),
            ]);
            return null;
        }

        $json = $createResp->json();
        $id = (string) (
            data_get($json, 'data.createOpportunity.id')
            ?? data_get($json, 'data.opportunity.id')
            ?? data_get($json, 'data.id')
            ?? ''
        );

        return $id !== '' ? ['id' => $id, 'stage' => $stage, 'created' => true] : null;
    }

    /**
     * Update TwentyCRM Company custom fields (`tipoCliente`, `servicios`, `mensualidad`).
     */
    public function updateCompanyProfile(
        string $companyId,
        ?string $tipoCliente = null,
        ?array $servicios = null,
        ?float $mensualidadUsd = null
    ): bool {
        $patch = [];
        $cleanTipo = $this->sanitizeTipoCliente($tipoCliente);
        if ($cleanTipo !== null) {
            $patch['tipoCliente'] = $cleanTipo;
        }
        $cleanServicios = $servicios !== null ? $this->sanitizeServicios($servicios) : [];
        if (!empty($cleanServicios)) {
            $patch['servicios'] = $cleanServicios;
        }
        if ($mensualidadUsd !== null && $mensualidadUsd > 0) {
            $patch['mensualidad'] = [
                'amountMicros' => (int) round($mensualidadUsd * 1_000_000),
                'currencyCode' => 'USD',
            ];
        }

        if (empty($patch)) {
            return false;
        }

        $resp = $this->client()->patch($this->apiUrl() . '/rest/companies/' . urlencode($companyId), $patch);
        if (!$resp->successful()) {
            Log::warning('[MikelMedia TwentyBridge] Failed to update Company profile', [
                'company_id' => $companyId,
                'status' => $resp->status(),
                'body' => substr($resp->body(), 0, 300),
            ]);
            return false;
        }

        return true;
    }

    /**
     * Create a Task in TwentyCRM and link it to Person/Company/Opportunity (e.g. 60-day renewal check-in).
     */
    public function createTaskForTargets(
        string $title,
        string $markdown,
        ?string $dueAtIso = null,
        ?string $personId = null,
        ?string $companyId = null,
        ?string $opportunityId = null
    ): ?array {
        $body = [
            'title' => Str::limit(trim($title), 200, ''),
            'status' => 'TODO',
            'bodyV2' => ['markdown' => $markdown],
        ];
        if ($dueAtIso !== null && trim($dueAtIso) !== '') {
            $body['dueAt'] = $dueAtIso;
        }

        $resp = $this->client()->post($this->apiUrl() . '/rest/tasks', $body);
        if (!$resp->successful()) {
            Log::warning('[MikelMedia TwentyBridge] Failed to create Task', [
                'status' => $resp->status(),
                'body' => substr($resp->body(), 0, 300),
            ]);
            return null;
        }

        $json = $resp->json();
        $taskId = (string) (
            data_get($json, 'data.createTask.id')
            ?? data_get($json, 'data.task.id')
            ?? data_get($json, 'data.id')
            ?? ''
        );

        if ($taskId !== '') {
            if ($personId) {
                $this->client()->post($this->apiUrl() . '/rest/taskTargets', [
                    'taskId' => $taskId,
                    'targetPersonId' => $personId,
                ]);
            }
            if ($companyId) {
                $this->client()->post($this->apiUrl() . '/rest/taskTargets', [
                    'taskId' => $taskId,
                    'targetCompanyId' => $companyId,
                ]);
            }
            if ($opportunityId) {
                $this->client()->post($this->apiUrl() . '/rest/taskTargets', [
                    'taskId' => $taskId,
                    'targetOpportunityId' => $opportunityId,
                ]);
            }
        }

        return $taskId !== '' ? ['id' => $taskId] : null;
    }

    /**
     * Find a Person in TwentyCRM by primaryEmail, or create one (and optionally Company).
     */
    public function findOrCreatePerson(string $email, string $fullName, ?string $companyName = null): array
    {
        $email = strtolower(trim($email));
        $resp = $this->client()->get($this->apiUrl() . '/rest/people', [
            'filter' => "emails.primaryEmail[eq]:{$email}",
            'limit' => 1,
        ]);

        if ($resp->successful()) {
            $people = data_get($resp->json(), 'data.people', []);
            if (is_array($people) && !empty($people[0]['id'])) {
                $existingCompanyId = $people[0]['companyId'] ?? null;
                if (!$existingCompanyId && $companyName !== null && trim($companyName) !== '') {
                    $existingCompanyId = $this->findOrCreateCompany(trim($companyName));
                }
                return [
                    'id' => (string) $people[0]['id'],
                    'companyId' => $existingCompanyId,
                    'created' => false,
                ];
            }
        }

        $companyId = null;
        if ($companyName !== null && trim($companyName) !== '') {
            $companyId = $this->findOrCreateCompany(trim($companyName));
        }

        $parts = preg_split('/\s+/', trim($fullName), 2) ?: [$fullName];
        $firstName = $parts[0] ?: 'Contacto';
        $lastName = $parts[1] ?? '';

        $body = [
            'name' => [
                'firstName' => $firstName,
                'lastName' => $lastName,
            ],
            'emails' => [
                'primaryEmail' => $email,
            ],
        ];
        if ($companyId) {
            $body['companyId'] = $companyId;
        }

        $createResp = $this->client()->post($this->apiUrl() . '/rest/people', $body);
        $createResp->throw();
        $json = $createResp->json();
        $created = data_get($json, 'data.createPerson')
            ?? data_get($json, 'data.person')
            ?? data_get($json, 'data')
            ?? [];

        return [
            'id' => (string) ($created['id'] ?? ''),
            'companyId' => $created['companyId'] ?? $companyId,
            'created' => true,
        ];
    }

    public function findOrCreateCompany(string $companyName): ?string
    {
        $companyName = trim($companyName);
        if ($companyName === '') {
            return null;
        }

        $resp = $this->client()->get($this->apiUrl() . '/rest/companies', [
            'filter' => "name[ilike]:%{$companyName}%",
            'limit' => 1,
        ]);

        if ($resp->successful()) {
            $companies = data_get($resp->json(), 'data.companies', []);
            if (is_array($companies) && !empty($companies[0]['id'])) {
                return (string) $companies[0]['id'];
            }
        }

        $createResp = $this->client()->post($this->apiUrl() . '/rest/companies', [
            'name' => $companyName,
        ]);
        if ($createResp->successful()) {
            $json = $createResp->json();
            return (string) (data_get($json, 'data.createCompany.id') ?? data_get($json, 'data.company.id') ?? '');
        }

        return null;
    }

    public function createNoteForTargets(
        string $title,
        string $markdown,
        ?string $personId = null,
        ?string $companyId = null,
        ?string $opportunityId = null
    ): array {
        $noteResp = $this->client()->post($this->apiUrl() . '/rest/notes', [
            'title' => $title,
            'bodyV2' => ['markdown' => $markdown],
        ]);
        $noteResp->throw();

        $json = $noteResp->json();
        $noteId = (string) (
            data_get($json, 'data.createNote.id')
            ?? data_get($json, 'data.note.id')
            ?? data_get($json, 'data.id')
            ?? ''
        );

        $linked = false;
        if ($noteId !== '' && $personId) {
            $linkResp = $this->client()->post($this->apiUrl() . '/rest/noteTargets', [
                'noteId' => $noteId,
                'targetPersonId' => $personId,
            ]);
            if ($linkResp->successful()) {
                $linked = true;
            } else {
                Log::warning('[MikelMedia TwentyBridge] Failed to link noteTarget person', [
                    'status' => $linkResp->status(),
                    'body' => substr($linkResp->body(), 0, 300),
                ]);
            }
        }

        if ($noteId !== '' && $companyId) {
            $linkResp = $this->client()->post($this->apiUrl() . '/rest/noteTargets', [
                'noteId' => $noteId,
                'targetCompanyId' => $companyId,
            ]);
            if ($linkResp->successful()) {
                $linked = true;
            }
        }

        if ($noteId !== '' && $opportunityId) {
            $linkResp = $this->client()->post($this->apiUrl() . '/rest/noteTargets', [
                'noteId' => $noteId,
                'targetOpportunityId' => $opportunityId,
            ]);
            if ($linkResp->successful()) {
                $linked = true;
            }
        }

        return ['id' => $noteId, 'linked' => $linked];
    }

    private function sanitizeServicios(array $servicios): array
    {
        return collect($servicios)
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->filter(fn ($s) => in_array($s, self::VALID_SERVICIOS, true))
            ->unique()
            ->values()
            ->all();
    }

    private function sanitizeTipoCliente(?string $tipo): ?string
    {
        if ($tipo === null) {
            return null;
        }
        $clean = strtoupper(trim($tipo));
        return in_array($clean, self::VALID_TIPO_CLIENTE, true) ? $clean : null;
    }

    private function extractDateOnly(string $timestamp): ?string
    {
        if (trim($timestamp) === '') {
            return null;
        }
        try {
            return Carbon::parse($timestamp)->format('Y-m-d');
        } catch (\Throwable) {
            return preg_match('/^(\d{4}-\d{2}-\d{2})/', $timestamp, $m) ? $m[1] : null;
        }
    }

    private function pickExternalAttendee(array $attendees): ?array
    {
        foreach ($attendees as $a) {
            if (!is_array($a)) {
                continue;
            }
            $email = strtolower(trim((string) ($a['email'] ?? '')));
            if ($email !== '' && !in_array($email, self::OWNER_EMAILS, true)) {
                return [
                    'name' => trim((string) ($a['name'] ?? '')),
                    'email' => $email,
                ];
            }
        }

        if (!empty($attendees[0]) && is_array($attendees[0])) {
            return [
                'name' => trim((string) ($attendees[0]['name'] ?? '')),
                'email' => strtolower(trim((string) ($attendees[0]['email'] ?? ''))),
            ];
        }

        return null;
    }

    private function extractResponseValue(array $responses, array $candidateKeys): ?string
    {
        foreach ($responses as $k => $v) {
            $lk = strtolower((string) $k);
            foreach ($candidateKeys as $needle) {
                if ($lk === $needle || str_contains($lk, $needle)) {
                    $val = is_array($v) ? ($v['value'] ?? '') : $v;
                    $str = trim((string) (is_array($val) ? implode(', ', $val) : $val));
                    if ($str !== '') {
                        return $str;
                    }
                }
            }
        }
        return null;
    }

    private function client()
    {
        return Http::timeout(20)
            ->withToken($this->apiKey())
            ->acceptJson()
            ->withHeaders(['User-Agent' => 'MikelMedia-TwentyBridge/1.0']);
    }

    private function apiUrl(): string
    {
        return rtrim((string) config('mikel_media.twenty.api_url', ''), '/');
    }

    private function apiKey(): string
    {
        return (string) config('mikel_media.twenty.api_key', '');
    }
}
