<?php

namespace App\MikelMedia\Services;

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

    public function __construct(
        private readonly TelegramNotifierService $telegram,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiUrl() !== '' && $this->apiKey() !== '';
    }

    /**
     * Handle Cal.com webhooks (PING, BOOKING_CREATED, BOOKING_RESCHEDULED, BOOKING_CANCELLED).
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
        $startTime = (string) ($data['startTime'] ?? '');
        $endTime = (string) ($data['endTime'] ?? '');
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
            default => '📅 Reunión Cal.com',
        };

        $noteTitle = trim("{$prefix}: {$eventTitle} — {$name}");

        $lines = [
            "### {$prefix} — {$eventTitle}",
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
            $person['companyId'] ?? null
        );

        $eName = TelegramNotifierService::esc($name);
        $eTitle = TelegramNotifierService::esc($eventTitle);
        $eStart = TelegramNotifierService::esc($startTime ?: 'Por confirmar');
        $eMail = $email !== '' ? ' (' . TelegramNotifierService::esc($email) . ')' : '';
        $this->telegram->send(
            "{$prefix}\n<b>Evento:</b> {$eTitle}\n<b>Cliente:</b> {$eName}{$eMail}\n<b>Fecha:</b> <code>{$eStart}</code>\n<i>Guardado automáticamente en TwentyCRM.</i>",
            [['text' => '📋 Abrir TwentyCRM', 'url' => 'https://twenty.professionalchameleon.com']]
        );

        return [
            'status' => 'synced',
            'event' => $event,
            'person' => $person,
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

        $markdown = implode("\n", $lines);
        $note = $this->createNoteForTargets(
            $noteTitle,
            $markdown,
            $person['id'] ?? null,
            $person['companyId'] ?? null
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
            'note_id' => $note['id'] ?? null,
            'linked' => $note['linked'] ?? false,
            'proposal_tagged' => $shouldTagPropuesta,
        ];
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
                return [
                    'id' => (string) $people[0]['id'],
                    'companyId' => $people[0]['companyId'] ?? null,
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

    public function createNoteForTargets(string $title, string $markdown, ?string $personId = null, ?string $companyId = null): array
    {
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
            $this->client()->post($this->apiUrl() . '/rest/noteTargets', [
                'noteId' => $noteId,
                'targetCompanyId' => $companyId,
            ]);
        }

        return ['id' => $noteId, 'linked' => $linked];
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
