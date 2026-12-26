<?php

namespace App\MikelMedia\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TaskViewBridgeService
{
    public const PROJECT_LISTS = [
        'kickoff' => '01 · Kick-Off & Accesos',
        'milestone_1' => '02 · Milestone 1 — Diagnóstico y Plan',
        'milestone_2' => '03 · Milestone 2 — Ejecución y Revisión',
        'milestone_3' => '04 · Milestone 3 — Entrega Final y QA',
        'closeout' => '05 · Cierre, Case Study y Renovación',
    ];

    public const CONTENT_STAGE_LISTS = [
        'Por grabar',
        'Por editar',
        'Programado',
        'Publicado',
    ];

    public function isConfigured(): bool
    {
        return $this->apiUrl() !== '' && $this->apiKey() !== '';
    }

    public function createGoal(string $name): string
    {
        return $this->postId('/module/goals', ['name' => $name]);
    }

    public function createList(string $goalId, string $name): string
    {
        return $this->postId('/module/goal_lists', [
            'goalId' => is_numeric($goalId) ? (int) $goalId : $goalId,
            'name' => $name,
        ]);
    }

    public function createTask(
        string $goalId,
        ?string $goalListId,
        string $description,
        ?string $note = null,
        ?string $endDate = null,
        ?string $endTime = null
    ): string {
        $payload = [
            'goalId' => is_numeric($goalId) ? (int) $goalId : $goalId,
            'description' => $description,
        ];
        if ($goalListId !== null && $goalListId !== '') {
            $payload['goalListId'] = is_numeric($goalListId) ? (int) $goalListId : $goalListId;
        }
        if ($note !== null && trim($note) !== '') {
            $payload['note'] = trim($note);
        }
        if ($endDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $payload['endDate'] = $endDate;
        }
        if ($endTime !== null && preg_match('/^\d{2}:\d{2}$/', $endTime)) {
            $payload['endTime'] = $endTime;
        }

        return $this->postId('/module/tasks', $payload);
    }

    /**
     * Provision a full Milestone + Case Study + Exit Interview + Renewal workspace for a Project client.
     */
    public function provisionProjectWorkspace(array $ctx): array
    {
        if (!$this->isConfigured()) {
            return ['status' => 'skipped', 'reason' => 'TaskView API not configured (MIKEL_TASKVIEW_API_KEY).'];
        }

        $clientName = trim((string) ($ctx['client_name'] ?? 'Cliente Mikel Media'));
        $invoiceNumber = trim((string) ($ctx['invoice_number'] ?? ''));
        $planSummary = trim((string) ($ctx['plan_summary'] ?? 'Proyecto Mikel Media'));
        $itemsMarkdown = trim((string) ($ctx['items_markdown'] ?? ''));
        $kickoffUrl = (string) ($ctx['kickoff_url'] ?? config('mikel_media.onboarding.kickoff_url', 'https://cal.com/mikelmartinez'));
        $startDate = $this->resolveAnchorDate($ctx['start_date'] ?? null);

        $goalName = $invoiceNumber !== ''
            ? "{$clientName} · Proyecto ({$invoiceNumber})"
            : "{$clientName} · Proyecto";

        $goalId = $this->createGoal($goalName);
        $listIds = [];
        foreach (self::PROJECT_LISTS as $key => $listName) {
            $listIds[$key] = $this->createList($goalId, $listName);
        }

        $scopeNote = "Cliente: {$clientName}"
            . ($invoiceNumber !== '' ? "\nFactura: {$invoiceNumber}" : '')
            . "\nAlcance: {$planSummary}"
            . ($itemsMarkdown !== '' ? "\n\n{$itemsMarkdown}" : '');

        $tasksBlueprint = [
            // 01 · Kick-Off & Accesos
            [
                'list' => 'kickoff',
                'desc' => 'Kick-Off Meeting y definir Fecha de Comienzo (Deadline)',
                'note' => "{$scopeNote}\n\nCal.com Kick-Off: {$kickoffUrl}\nGrabar en Yogurt (carpeta TwentyCRM) y fijar fecha oficial de comienzo + fechas de milestones.",
                'days' => 2,
            ],
            [
                'list' => 'kickoff',
                'desc' => 'Recopilar accesos, brand kit y requerimientos del cliente',
                'note' => 'Confirmar accesos técnicos, dominios/hosting, logos, credenciales y persona que aprueba cada milestone.',
                'days' => 3,
            ],
            // 02 · Milestone 1
            [
                'list' => 'milestone_1',
                'desc' => 'Milestone 1: Diagnóstico, arquitectura y aprobación de plan',
                'note' => 'Definir entregables exactos y validar con el cliente antes de construir.',
                'days' => 7,
            ],
            [
                'list' => 'milestone_1',
                'desc' => 'Documentar punto de partida (Antes) para Case Study',
                'note' => 'Guardar en TwentyCRM: problema inicial, métricas actuales y capturas del estado base.',
                'days' => 7,
            ],
            // 03 · Milestone 2
            [
                'list' => 'milestone_2',
                'desc' => 'Milestone 2: Construcción principal y sesión de revisión',
                'note' => 'Presentar avance, recopilar ajustes aprobados y actualizar fecha de entrega.',
                'days' => 14,
            ],
            [
                'list' => 'milestone_2',
                'desc' => 'Documentar avances y decisiones clave del Milestone 2 (Case Study)',
                'note' => 'Capturas de progreso, soluciones técnicas implementadas y feedback del cliente.',
                'days' => 14,
            ],
            // 04 · Milestone 3
            [
                'list' => 'milestone_3',
                'desc' => 'Milestone 3: QA final, entrega oficial y cierre de balance en Invoice Ninja',
                'note' => 'Verificar entregables, confirmar cobro de cuota final en Invoice Ninja y registrar pago en TwentyCRM.',
                'days' => 21,
            ],
            // 05 · Cierre, Case Study y Renovación
            [
                'list' => 'closeout',
                'desc' => 'Compilar Case Study (Problema -> Solución -> Resultados)',
                'note' => 'Consolidar las notas de Milestones 1–3 y solicitar aprobación del cliente para publicar caso de éxito.',
                'days' => 23,
            ],
            [
                'list' => 'closeout',
                'desc' => 'Realizar Exit Interview (Cal.com + Yogurt)',
                'note' => 'Llamada de 15–20 min: qué funcionó bien, qué mejorar, permiso de Case Study y próximos pasos.',
                'days' => 24,
            ],
            [
                'list' => 'closeout',
                'desc' => 'Solicitar Review en Google y testimonio del cliente',
                'note' => 'Enviar enlace directo de Google Review el mismo día del Exit Interview.',
                'days' => 25,
            ],
            [
                'list' => 'closeout',
                'desc' => 'Definir renovación, retainer mensual o Fase 2 (o tarea 60d en TwentyCRM)',
                'note' => 'Si renueva o pide Fase 2: mover Exit Interview a carpeta Propuestas (#propuesta). Si cierra por ahora: dejar recordatorio a 60 días en TwentyCRM.',
                'days' => 26,
            ],
        ];

        $createdTasks = [];
        foreach ($tasksBlueprint as $tb) {
            $due = $startDate->copy()->addDays($tb['days'])->format('Y-m-d');
            $createdTasks[] = $this->createTask(
                $goalId,
                $listIds[$tb['list']] ?? null,
                $tb['desc'],
                $tb['note'],
                $due,
                '17:00'
            );
        }

        return [
            'status' => 'created',
            'goal_id' => $goalId,
            'goal_name' => $goalName,
            'lists' => $listIds,
            'tasks_count' => count($createdTasks),
        ];
    }

    /**
     * Fallback content production workspace in TaskView (used only when Review hook is not configured).
     */
    public function provisionContentFallbackWorkspace(array $ctx): array
    {
        if (!$this->isConfigured()) {
            return ['status' => 'skipped', 'reason' => 'TaskView API not configured (MIKEL_TASKVIEW_API_KEY).'];
        }

        $clientName = trim((string) ($ctx['client_name'] ?? 'Cliente Mikel Media'));
        $startDate = $this->resolveAnchorDate($ctx['start_date'] ?? null);

        $goalName = "{$clientName} · Contenido";
        $goalId = $this->createGoal($goalName);
        $listIds = [];
        foreach (self::CONTENT_STAGE_LISTS as $stageName) {
            $listIds[$stageName] = $this->createList($goalId, $stageName);
        }

        $this->createTask(
            $goalId,
            $listIds['Por grabar'] ?? null,
            'Kick-Off + Fecha de comienzo + crear primer pack en Review',
            'Configurar cliente en review.mikel.media y subir el primer pack de piezas para aprobación.',
            $startDate->copy()->addDays(2)->format('Y-m-d'),
            '17:00'
        );

        return [
            'status' => 'created',
            'goal_id' => $goalId,
            'goal_name' => $goalName,
            'lists' => $listIds,
        ];
    }

    private function resolveAnchorDate(?string $startDate): Carbon
    {
        if ($startDate !== null && trim($startDate) !== '') {
            try {
                return Carbon::parse($startDate, 'America/Puerto_Rico');
            } catch (\Throwable) {
                // fallback to today PR time
            }
        }
        return Carbon::now('America/Puerto_Rico');
    }

    private function postId(string $path, array $body): string
    {
        $req = Http::timeout(12)
            ->withToken($this->apiKey())
            ->acceptJson()
            ->withHeaders(['User-Agent' => 'MikelMedia-TaskViewBridge/1.0']);

        $cfId = (string) config('mikel_media.taskview.cf_access_client_id', '');
        $cfSecret = (string) config('mikel_media.taskview.cf_access_client_secret', '');
        if ($cfId !== '' && $cfSecret !== '') {
            $req = $req->withHeaders([
                'CF-Access-Client-Id' => $cfId,
                'CF-Access-Client-Secret' => $cfSecret,
            ]);
        }

        $resp = $req->post($this->apiUrl() . $path, $body);
        if (!$resp->successful()) {
            Log::warning('[MikelMedia TaskViewBridge] Request failed', [
                'path' => $path,
                'status' => $resp->status(),
                'body' => substr($resp->body(), 0, 300),
            ]);
            throw new \RuntimeException("TaskView POST {$path} HTTP {$resp->status()}");
        }

        $id = data_get($resp->json(), 'response.id');
        if ($id === null || $id === '') {
            throw new \RuntimeException("TaskView POST {$path}: response missing id");
        }

        return (string) $id;
    }

    private function apiUrl(): string
    {
        return rtrim((string) config('mikel_media.taskview.api_url', ''), '/');
    }

    private function apiKey(): string
    {
        return (string) config('mikel_media.taskview.api_key', '');
    }
}
