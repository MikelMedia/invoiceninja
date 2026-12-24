<?php

namespace App\MikelMedia\Services;

use App\Factory\ClientContactFactory;
use App\Factory\ClientFactory;
use App\Factory\InvoiceItemFactory;
use App\Factory\QuoteFactory;
use App\MikelMedia\Models\Approval;
use App\Models\Client;
use App\Models\Company;
use App\Models\Product;
use App\Models\Quote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AiProposalEngineService
{
    public function __construct(
        private readonly ApprovalWorkflowService $approvalWorkflow,
        private readonly TelegramNotifierService $telegram,
    ) {
    }

    /**
     * Normalize either a TwentyCRM webhook payload or a direct JSON request into a structured brief.
     */
    public function normalizeIncomingPayload(array $payload): array
    {
        // TwentyCRM webhook shape: { eventName, record: { id, title, bodyV2: { markdown, blocknote }, company, person } }
        if (isset($payload['record']) && is_array($payload['record'])) {
            $record = $payload['record'];
            $markdown = (string) ($record['bodyV2']['markdown']
                ?? $record['body']
                ?? $record['description']
                ?? '');

            if (trim($markdown) === '' && !empty($record['bodyV2']['blocknote'])) {
                $markdown = $this->extractTextFromBlocknote($record['bodyV2']['blocknote']);
            }

            $rawTitle = trim((string) ($record['title'] ?? ''));
            $inferredClientFromTitle = trim((string) preg_replace(
                '/^(#?propuesta|cotizaci[oó]n|reuni[oó]n(\s+con)?|meeting(\s+with)?|proposal|quote)\s*[:\-–—]?\s*/iu',
                '',
                (string) preg_replace('/#(propuesta|proposal|quote)\b/iu', '', $rawTitle)
            ));

            $clientName = $record['company']['name']
                ?? trim(($record['person']['name']['firstName'] ?? '') . ' ' . ($record['person']['name']['lastName'] ?? ''))
                ?: ($payload['client_name'] ?? ($inferredClientFromTitle !== '' ? $inferredClientFromTitle : 'Prospecto TwentyCRM'));

            $clientEmail = $record['person']['emails']['primaryEmail']
                ?? $record['email']
                ?? ($payload['client_email'] ?? null);

            return [
                'source' => 'twenty_crm',
                'crm_reference' => (string) ($record['id'] ?? $payload['eventName'] ?? ''),
                'title' => $rawTitle !== '' ? $rawTitle : 'Propuesta Mikel Media',
                'client_name' => $clientName,
                'client_email' => $clientEmail,
                'meeting_notes' => trim($rawTitle . "\n" . $markdown),
                'budget' => isset($payload['budget']) ? (float) $payload['budget'] : null,
            ];
        }

        return [
            'source' => (string) ($payload['source'] ?? 'ai_agent'),
            'crm_reference' => $payload['crm_reference'] ?? null,
            'title' => (string) ($payload['title'] ?? 'Propuesta Mikel Media'),
            'client_name' => (string) ($payload['client_name'] ?? 'Cliente Prospecto'),
            'client_email' => $payload['client_email'] ?? null,
            'meeting_notes' => (string) ($payload['meeting_notes'] ?? ''),
            'budget' => isset($payload['budget']) && $payload['budget'] !== '' ? (float) $payload['budget'] : null,
        ];
    }

    /**
     * Analyze meeting notes against the company's live Invoice Ninja product catalog,
     * create a draft Quote, and place it into Pending Approval.
     *
     * @return array{quote:Quote, approval:Approval, analysis:array}
     */
    public function generateProposalFromNotes(Company $company, int $userId, array $rawPayload): array
    {
        $brief = $this->normalizeIncomingPayload($rawPayload);
        $catalog = $this->loadCatalog($company);
        $analysis = $this->analyzeWithAiOrHeuristic($brief, $catalog);

        // Apply Mikel Media bundle rule: if a Social Media plan + Ads plan are both chosen, bonify Ads Setup ($0)
        $analysis = $this->applyBundleRules($analysis, $catalog);

        $client = $this->resolveOrCreateClient($company, $userId, $brief['client_name'], $brief['client_email']);
        $quote = $this->createQuoteFromAnalysis($company, $userId, $client, $brief, $analysis);

        $approval = $this->approvalWorkflow->submitForApproval(
            $company->id,
            'quote',
            $quote->id,
            [
                'source' => $brief['source'],
                'crm_reference' => $brief['crm_reference'],
                'meeting_notes' => $brief['meeting_notes'],
                'ai_rationale' => $analysis['rationale'] ?? '',
                'ai_recommendations' => $analysis,
            ]
        );

        $eClient = TelegramNotifierService::esc((string) ($client->name ?: 'Cliente'));
        $eEngine = strtoupper((string) ($analysis['engine'] ?? 'AI'));
        $amt = number_format((float) $quote->amount, 2);
        $itemsCount = count($analysis['selected_items'] ?? []);
        $this->telegram->send(
            "⚡ <b>Nueva Propuesta IA en Pending Approval</b>\n<b>Cliente:</b> {$eClient}\n<b>Total estimado:</b> \${$amt} USD ({$itemsCount} servicios)\n<b>Motor:</b> <code>{$eEngine}</code> | <b>Quote:</b> <code>{$quote->number}</code>",
            [['text' => '⚡ Revisar y Publicar en Mikel Hub', 'url' => url('/mikel?tab=approvals')]]
        );

        return [
            'quote' => $quote,
            'approval' => $approval,
            'analysis' => $analysis,
        ];
    }

    /**
     * Load live products from Invoice Ninja (falling back to config if not seeded yet).
     */
    public function loadCatalog(Company $company): array
    {
        $products = Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_deleted', false)
            ->get();

        if ($products->isEmpty()) {
            return config('mikel_media.services', []);
        }

        return $products->map(function (Product $p) {
            return [
                'product_key' => $p->product_key,
                'name' => $p->custom_value3 ?: $p->product_key,
                'category' => $p->custom_value1 ?: 'general',
                'billing_cycle' => $p->custom_value2 ?: 'one_time',
                'price' => (float) $p->price,
                'notes' => (string) $p->notes,
                'keywords' => array_filter(array_map('trim', explode(',', (string) $p->custom_value4))),
            ];
        })->values()->all();
    }

    private function analyzeWithAiOrHeuristic(array $brief, array $catalog): array
    {
        $provider = strtolower((string) config('mikel_media.ai.provider', 'heuristic'));
        $apiKey = (string) config('mikel_media.ai.api_key', '');
        $baseUrl = (string) config('mikel_media.ai.base_url', '');

        $canCall = ($provider === 'omniroute' && $baseUrl !== '')
            || ($apiKey !== '' && in_array($provider, ['gemini', 'anthropic', 'openai'], true));

        if ($canCall) {
            try {
                $llmResult = $this->callLlmProvider($provider, $apiKey, $brief, $catalog);
                if (!empty($llmResult['selected_items'])) {
                    $llmResult['engine'] = $provider;
                    return $llmResult;
                }
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia AI Proposal] LLM call failed, falling back to heuristic matcher', [
                    'provider' => $provider,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->heuristicMatch($brief, $catalog);
    }

    private function callLlmProvider(string $provider, string $apiKey, array $brief, array $catalog): array
    {
        $catalogJson = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $systemPrompt = <<<PROMPT
Eres el estratega comercial de Mikel Media (agencia creativa, Social Media, pauta digital, producción audiovisual, fotografía, desarrollo web, auditorías, consultoría, talleres y gerencia de proyectos).
Analiza las notas de reunión de un prospecto y selecciona los servicios más adecuados EXCLUSIVAMENTE del catálogo provisto.
Reglas clave:
- Usa "A.I." o "Inteligencia Artificial" (nunca "IA") y "Social Media" (nunca "RR.SS.").
- Los planes "MM-P2027-*" (Plan 2027) son una oferta selectiva: selecciónalos SOLO si las notas mencionan explícitamente "Plan 2027"; de lo contrario usa los planes regulares "MM-SOCIAL-*".
- En servicios web, nunca menciones nombres de terceros: siempre se presentan como servicios de Mikel Media en colaboración con partners tecnológicos certificados de Mikel Media.
Devuelve SOLO JSON válido con esta estructura exacta:
{
  "summary": "Resumen ejecutivo de 2 líneas para el cliente",
  "rationale": "Por qué seleccionaste cada servicio basado en las notas de la reunión",
  "recommended_payment_template": "50_50 | 30_40_30 | monthly_3 | none",
  "selected_items": [
    { "product_key": "KEY_DEL_CATALOGO", "quantity": 1, "price": 650, "reason": "Justificación breve" }
  ]
}
PROMPT;

        $userPrompt = "Cliente: {$brief['client_name']}\nPresupuesto mencionado: " . ($brief['budget'] ? '$' . $brief['budget'] : 'No especificado')
            . "\n\nNOTAS DE REUNIÓN:\n{$brief['meeting_notes']}\n\nCATÁLOGO ACTUAL DE MIKEL MEDIA:\n{$catalogJson}";

        $timeout = (int) config('mikel_media.ai.timeout', 45);
        $rawText = '';

        if ($provider === 'gemini') {
            $model = config('mikel_media.ai.model') ?: 'gemini-2.5-flash';
            $resp = Http::timeout($timeout)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}", [
                    'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
                    'generationConfig' => ['responseMimeType' => 'application/json'],
                ]);
            $resp->throw();
            $rawText = (string) data_get($resp->json(), 'candidates.0.content.parts.0.text', '');
        } elseif ($provider === 'anthropic') {
            $model = config('mikel_media.ai.model') ?: 'claude-sonnet-4-20250514';
            $resp = Http::timeout($timeout)
                ->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01',
                ])
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model,
                    'max_tokens' => 1400,
                    'system' => $systemPrompt,
                    'messages' => [['role' => 'user', 'content' => $userPrompt]],
                ]);
            $resp->throw();
            $rawText = (string) data_get($resp->json(), 'content.0.text', '');
        } elseif (in_array($provider, ['openai', 'omniroute'], true)) {
            $baseUrl = rtrim((string) config('mikel_media.ai.base_url', ''), '/');
            $endpoint = $baseUrl !== ''
                ? (str_ends_with($baseUrl, '/chat/completions') ? $baseUrl : "{$baseUrl}/chat/completions")
                : 'https://api.openai.com/v1/chat/completions';

            $model = config('mikel_media.ai.model') ?: ($provider === 'omniroute' ? 'default' : 'gpt-4o-mini');
            $request = Http::timeout($timeout)->withoutRedirecting();
            if ($apiKey !== '') {
                $request = $request->withToken($apiKey);
            }

            if ($provider === 'omniroute' && $baseUrl !== '') {
                $cfId = (string) config('mikel_media.ai.cf_access_client_id', '');
                $cfSecret = (string) config('mikel_media.ai.cf_access_client_secret', '');
                if ($cfId !== '' && $cfSecret !== '') {
                    $request = $request->withHeaders([
                        'CF-Access-Client-Id' => $cfId,
                        'CF-Access-Client-Secret' => $cfSecret,
                    ]);
                }
            }

            $body = [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ];
            if ($provider === 'openai') {
                $body['response_format'] = ['type' => 'json_object'];
            }

            $resp = $request->post($endpoint, $body);
            $resp->throw();
            $rawText = (string) data_get($resp->json(), 'choices.0.message.content', '');
        }

        // Strip markdown code fences and any surrounding prose if present
        $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($rawText)));
        $decoded = json_decode($clean, true);
        if (!is_array($decoded)) {
            $firstBrace = strpos($clean, '{');
            $lastBrace = strrpos($clean, '}');
            if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                $decoded = json_decode(substr($clean, $firstBrace, $lastBrace - $firstBrace + 1), true);
            }
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Deterministic bilingual ES/EN matcher so proposals work out-of-the-box locally without an LLM key.
     */
    private function heuristicMatch(array $brief, array $catalog): array
    {
        $text = Str::lower(Str::ascii($brief['meeting_notes']));
        $byKey = collect($catalog)->keyBy('product_key');
        $selected = [];

        // 1. Redes Sociales tier detection
        if (preg_match('/redes|social media|instagram|facebook|tiktok|linkedin|posts|publicaciones/', $text)) {
            if (preg_match('/linkedin|youtube shorts|4 redes|escala|diari|agresiv|corporativ/', $text) && $byKey->has('MM-SOCIAL-ESCALA')) {
                $selected[] = $this->pick($byKey->get('MM-SOCIAL-ESCALA'), 'Se detectó necesidad de presencia intensiva multicanal (hasta 4 redes + 2 sesiones).');
            } elseif (preg_match('/tiktok|reels|grabaci|3 redes|crecimiento/', $text) && $byKey->has('MM-SOCIAL-CRECIMIENTO')) {
                $selected[] = $this->pick($byKey->get('MM-SOCIAL-CRECIMIENTO'), 'Se detectó necesidad de Instagram/Facebook + TikTok con Reels y sesión de grabación.');
            } elseif ($byKey->has('MM-SOCIAL-ESENCIAL')) {
                $selected[] = $this->pick($byKey->get('MM-SOCIAL-ESENCIAL'), 'Plan base recomendado para presencia consistente en Instagram y Facebook.');
            }
        }

        // 2. Mercadeo / Ads detection
        if (preg_match('/anuncios|pauta|ads|publicidad|mercadeo|campana|leads|trafico/', $text)) {
            if (preg_match('/google ads|google|search|sem|omnichannel|embudo|conversiones/', $text) && $byKey->has('MM-ADS-OMNICHANNEL')) {
                $selected[] = $this->pick($byKey->get('MM-ADS-OMNICHANNEL'), 'Se mencionó captación en Meta y Google Ads con medición de conversiones.');
            } elseif ($byKey->has('MM-ADS-META')) {
                $selected[] = $this->pick($byKey->get('MM-ADS-META'), 'Se detectó necesidad de pauta y optimización semanal en Meta Ads.');
            }
            if ($byKey->has('MM-ADS-SETUP')) {
                $selected[] = $this->pick($byKey->get('MM-ADS-SETUP'), 'Configuración inicial de Píxel, eventos y estructura de campañas.');
            }
        }

        // 3. Web / Landing Page
        if (preg_match('/pagina web|sitio web|website|web corporativa|rediseno web/', $text) && $byKey->has('MM-WEB-CORP')) {
            $selected[] = $this->pick($byKey->get('MM-WEB-CORP'), 'El cliente requiere sitio web completo con integración de formularios y SEO inicial.');
        } elseif (preg_match('/landing|aterrizaje|captura/', $text) && $byKey->has('MM-WEB-LANDING')) {
            $selected[] = $this->pick($byKey->get('MM-WEB-LANDING'), 'Landing page optimizada para conversión de campañas y leads.');
        }

        // 4. Fotografía
        if (preg_match('/foto|fotografia|sesion de fotos|retrato|branding photo/', $text) && $byKey->has('MM-FOTO-SESION')) {
            $selected[] = $this->pick($byKey->get('MM-FOTO-SESION'), 'Sesión fotográfica profesional (2h) para alimentar web y redes.');
        }

        // 5. Creación de contenido / Video / Eventos / Podcast / Talleres
        if (preg_match('/video para anuncios|comercial|storyboard|guion|produccion de video|creacion de contenido/', $text) && $byKey->has('MM-VIDEO-ADS-PACK')) {
            $selected[] = $this->pick($byKey->get('MM-VIDEO-ADS-PACK'), 'Producción de 3 videos con libreto y storyboard orientados a conversión.');
        } elseif (preg_match('/reels adicionales|mas reels|video corto/', $text) && $byKey->has('MM-REELS-ADDON')) {
            $selected[] = $this->pick($byKey->get('MM-REELS-ADDON'), 'Pack de 4 Reels adicionales para impulsar alcance y anuncios.');
        }

        if (preg_match('/evento|cobertura|actividad|recap/', $text) && $byKey->has('MM-EVENTO-VIDEO-FOTO')) {
            $selected[] = $this->pick($byKey->get('MM-EVENTO-VIDEO-FOTO'), 'Cobertura audiovisual de evento en video horizontal, clips verticales y fotos.');
        }
        if (preg_match('/podcast|episodio/', $text) && $byKey->has('MM-PODCAST-CAM')) {
            $selected[] = $this->pick($byKey->get('MM-PODCAST-CAM'), 'Servicio mensual de grabación de podcast con corrección de color.');
        }
        if (preg_match('/taller|charla|capacitacion|workshop|ciberseguridad/', $text) && $byKey->has('MM-TALLER-IA')) {
            $selected[] = $this->pick($byKey->get('MM-TALLER-IA'), 'Taller práctico de 90 minutos adaptado a la audiencia del cliente.');
        }

        // Also match any custom user-added services in Invoice Ninja by keyword or name
        $chosenKeys = collect($selected)->pluck('product_key')->all();
        foreach ($catalog as $svc) {
            if (in_array($svc['product_key'], $chosenKeys, true) || Str::startsWith($svc['product_key'], 'MM-')) {
                continue;
            }
            $haystack = array_merge([$svc['name']], $svc['keywords'] ?? []);
            foreach ($haystack as $kw) {
                $kwNorm = Str::lower(Str::ascii((string) $kw));
                if (strlen($kwNorm) >= 3 && str_contains($text, $kwNorm)) {
                    $selected[] = $this->pick($svc, "Coincidencia con servicio personalizado del catálogo ('{$kw}').");
                    break;
                }
            }
        }

        if (empty($selected) && !empty($catalog)) {
            $selected[] = $this->pick($catalog[0], 'Servicio base sugerido al no detectar palabras clave específicas (revisar en aprobación).');
        }

        $total = collect($selected)->sum(fn ($i) => $i['price'] * $i['quantity']);
        $recommendedPlan = $total >= 1500 ? '50_50' : 'none';

        return [
            'engine' => 'heuristic',
            'summary' => "Propuesta generada automáticamente para {$brief['client_name']} basada en las notas de reunión.",
            'rationale' => implode("\n", array_map(fn ($i) => "• {$i['name']} (\${$i['price']}): {$i['reason']}", $selected)),
            'recommended_payment_template' => $recommendedPlan,
            'selected_items' => $selected,
        ];
    }

    private function pick(array $service, string $reason): array
    {
        return [
            'product_key' => $service['product_key'],
            'name' => $service['name'] ?? $service['product_key'],
            'notes' => $service['notes'] ?? '',
            'quantity' => 1,
            'price' => (float) ($service['price'] ?? 0),
            'reason' => $reason,
        ];
    }

    /**
     * Mikel Media commercial rule: Combining Social Media + Ads bonifies Ads Setup ($350 -> $0).
     */
    private function applyBundleRules(array $analysis, array $catalog): array
    {
        $items = $analysis['selected_items'] ?? [];
        $keys = collect($items)->pluck('product_key')->all();
        $hasSocial = (bool) collect($keys)->first(fn ($k) => str_starts_with((string) $k, 'MM-SOCIAL-'));
        $hasAds = (bool) collect($keys)->first(fn ($k) => in_array($k, ['MM-ADS-META', 'MM-ADS-OMNICHANNEL'], true));

        if ($hasSocial && $hasAds) {
            foreach ($items as &$item) {
                if (($item['product_key'] ?? '') === 'MM-ADS-SETUP') {
                    $item['price'] = 0.0;
                    $item['reason'] = 'Bonificado ($0) por combinar Manejo de Redes Sociales + Anuncios.';
                }
            }
            unset($item);
            $analysis['selected_items'] = $items;
            $analysis['rationale'] = trim(($analysis['rationale'] ?? '') . "\n• Regla comercial Mikel Media aplicada: Setup de Campañas bonificado ($0) por paquete combinado.");
        }

        // Hydrate full notes from catalog if LLM only returned product_key
        $byKey = collect($catalog)->keyBy('product_key');
        foreach ($analysis['selected_items'] as &$item) {
            $svc = $byKey->get($item['product_key'] ?? '');
            if ($svc) {
                $item['name'] = $item['name'] ?? $svc['name'];
                $item['notes'] = $item['notes'] ?? $svc['notes'];
                $item['price'] = isset($item['price']) ? (float) $item['price'] : (float) $svc['price'];
            }
        }
        unset($item);

        return $analysis;
    }

    private function resolveOrCreateClient(Company $company, int $userId, string $name, ?string $email): Client
    {
        $query = Client::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_deleted', false);

        $existing = $query->where('name', $name)->first();
        if ($existing) {
            return $existing;
        }

        $client = ClientFactory::create($company->id, $userId);
        $client->name = $name;
        $client->save();

        $contact = ClientContactFactory::create($company->id, $userId);
        $contact->client_id = $client->id;
        $contact->first_name = Str::before($name, ' ') ?: $name;
        $contact->last_name = Str::contains($name, ' ') ? Str::after($name, ' ') : '';
        $contact->email = $email ?: Str::slug($name) . '@prospecto.local';
        $contact->is_primary = true;
        $contact->save();

        return $client->fresh('contacts');
    }

    private function createQuoteFromAnalysis(
        Company $company,
        int $userId,
        Client $client,
        array $brief,
        array $analysis
    ): Quote {
        $quote = QuoteFactory::create($company->id, $userId);
        $quote->client_id = $client->id;
        $quote->number = 'MM-Q-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        $quote->date = now()->format('Y-m-d');
        $quote->due_date = now()->addDays(15)->format('Y-m-d');
        $quote->public_notes = $analysis['summary'] ?? "Propuesta personalizada de Mikel Media para {$client->name}.";
        $quote->private_notes = "[PENDING APPROVAL // SOURCE: {$brief['source']}]\n" . ($analysis['rationale'] ?? '');
        $quote->terms = 'Propuesta válida por 15 días. Opciones de plan de pago y split billing disponibles al aprobar.';

        $lineItems = [];
        $total = 0.0;
        $sort = 0;

        foreach ($analysis['selected_items'] as $entry) {
            $qty = max(1, (float) ($entry['quantity'] ?? 1));
            $cost = (float) ($entry['price'] ?? 0);
            $lineTotal = round($qty * $cost, 2);
            $total += $lineTotal;

            $item = InvoiceItemFactory::create();
            $item->product_key = (string) ($entry['product_key'] ?? 'SERVICIO');
            $item->notes = trim(($entry['name'] ?? '') . "\n" . ($entry['notes'] ?? ''));
            $item->quantity = $qty;
            $item->cost = $cost;
            $item->net_cost = $cost;
            $item->line_total = $lineTotal;
            $item->gross_line_total = $lineTotal;
            $item->sort_id = $sort++;
            $item->type_id = '2'; // Service
            $lineItems[] = $item;
        }

        $quote->line_items = $lineItems;
        $quote->amount = round($total, 2);
        $quote->balance = round($total, 2);
        $quote->save();

        return $quote->fresh('client');
    }

    /**
     * Extract plain text from TwentyCRM's BlockNote JSON string when markdown is not populated.
     */
    private function extractTextFromBlocknote(mixed $blocknote): string
    {
        $decoded = is_string($blocknote) ? json_decode($blocknote, true) : $blocknote;
        if (!is_array($decoded)) {
            return '';
        }

        $chunks = [];
        $walk = function (mixed $node) use (&$walk, &$chunks): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['text']) && is_string($node['text'])) {
                $chunks[] = $node['text'];
            }
            foreach ($node as $key => $val) {
                if ($key !== 'text' && is_array($val)) {
                    $walk($val);
                }
            }
        };
        $walk($decoded);

        return trim(implode(' ', array_filter(array_map('trim', $chunks))));
    }
}
