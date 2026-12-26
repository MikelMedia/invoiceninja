<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mikel Media // Billing Control Center</title>
    <link rel="icon" href="{{ asset('images/mikel-media/favicon.svg') }}" type="image/svg+xml">
    <meta name="theme-color" content="#080F1D">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600&family=Poppins:wght@600;700;800&family=Source+Sans+3:wght@400;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/mikel-cyberpunk.css') }}">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        .mm-wrap { max-width: 1280px; margin: 0 auto; padding: 24px 20px 64px; }
        .mm-topbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding-bottom: 18px; border-bottom: 1px solid var(--mm-border-strong); margin-bottom: 22px; }
        .mm-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 24px; }
        .mm-tab { font-family: var(--mm-font-mono); font-size: 12px; letter-spacing: 0.08em; text-transform: uppercase; padding: 10px 16px; text-decoration: none; border: 1px solid var(--mm-border); background: rgba(20, 35, 56, 0.72); color: var(--mm-text-muted); }
        .mm-tab.active { background: linear-gradient(135deg, var(--mm-purple), #376d7c); border-color: var(--mm-teal); color: #fff; box-shadow: var(--mm-glow-teal); }
        .mm-grid-2 { display: grid; grid-template-columns: 1fr; gap: 22px; }
        @media (min-width: 960px) { .mm-grid-2 { grid-template-columns: 1.1fr 0.9fr; } }
        .mm-card { background: rgba(15, 28, 46, 0.86); border: 1px solid var(--mm-border-strong); padding: 22px; margin-bottom: 18px; position: relative; }
        .mm-card-title { font-family: var(--mm-font-heading); font-size: 18px; font-weight: 700; margin-bottom: 14px; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .mm-field { margin-bottom: 14px; }
        .mm-field label { display: block; margin-bottom: 6px; }
        .mm-field input, .mm-field select, .mm-field textarea { width: 100%; padding: 10px 12px; font-size: 14px; }
        .mm-btn { padding: 10px 18px; cursor: pointer; font-size: 12px; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; }
        .mm-pill { display: inline-block; font-family: var(--mm-font-mono); font-size: 11px; padding: 3px 9px; letter-spacing: 0.08em; text-transform: uppercase; }
        .mm-pill-pending { background: rgba(242,120,92,0.18); border: 1px solid var(--mm-coral); color: var(--mm-coral-bright); }
        .mm-pill-approved, .mm-pill-paid { background: rgba(78,191,191,0.16); border: 1px solid var(--mm-teal); color: var(--mm-teal-bright); }
        .mm-pill-rejected { background: rgba(239,68,68,0.18); border: 1px solid #f87171; color: #fca5a5; }
        .mm-pill-draft { background: rgba(125,70,140,0.28); border: 1px solid var(--mm-purple-light); color: #e2b8f0; }
        .mm-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .mm-table th, .mm-table td { padding: 11px 12px; text-align: left; }
        .mm-flash { padding: 12px 16px; margin-bottom: 18px; font-family: var(--mm-font-mono); font-size: 12px; }
        .mm-code { background: #060b16; border: 1px solid var(--mm-border); padding: 14px; font-family: var(--mm-font-mono); font-size: 12px; color: var(--mm-teal-bright); overflow-x: auto; white-space: pre-wrap; }
        .mm-progress { height: 6px; background: rgba(78,191,191,0.16); width: 100%; margin-top: 8px; }
        .mm-progress-fill { height: 100%; background: linear-gradient(90deg, var(--mm-purple), var(--mm-teal)); }
    </style>
</head>
<body class="mm-cyberpunk">
<div class="mm-wrap">
    <div class="mm-topbar">
        <div style="display:flex;align-items:center;gap:16px;">
            <img src="{{ asset('images/mikel-media/logo-dark.svg') }}" alt="Mikel Media" style="height:40px;">
            <div>
                <div class="mm-cyber-tag"><span class="mm-cyber-tag-dot"></span>BILLING CONTROL CENTER // v5.14</div>
                <div style="font-family:var(--mm-font-mono);font-size:11px;color:var(--mm-text-muted);margin-top:4px;">
                    MCP: {{ config('mcp.enabled', env('MCP_ENABLED')) ? 'ONLINE (/api/v1/mcp)' : 'OFFLINE' }} &nbsp;|&nbsp;
                    AI ENGINE: {{ strtoupper((string) config('mikel_media.ai.provider', 'heuristic')) }} &nbsp;|&nbsp;
                    PDF: GOTENBERG v8
                </div>
            </div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <a href="{{ url('/') }}" class="mm-btn button-secondary">← Admin Invoice Ninja</a>
            <a href="{{ config('mikel_media.pitchseal.public_url', 'https://proposals.mikel.media') }}/app/dashboard" target="_blank" rel="noopener" class="mm-btn button-secondary">⚡ PitchSeal ↗</a>
            @if($company)
            <form method="POST" action="{{ route('mikel.seed_catalog') }}">
                @csrf
                <button type="submit" class="mm-btn button-secondary">↻ Sync Catálogo ({{ count($catalog) }})</button>
            </form>
            @endif
        </div>
    </div>

    @if(session('mm_success'))
        <div class="mm-flash alert-success">✓ {{ session('mm_success') }}</div>
    @endif
    @if(session('mm_error'))
        <div class="mm-flash alert-failure">✕ {{ session('mm_error') }}</div>
    @endif
    @if($errors->any())
        <div class="mm-flash alert-failure">{{ implode(' | ', $errors->all()) }}</div>
    @endif

    @if(!$company)
        <div class="mm-cyber-panel">
            <h2 style="font-size:20px;margin-bottom:8px;">Completa la inicialización de Invoice Ninja primero</h2>
            <p style="color:var(--mm-text-muted);margin-bottom:16px;">Aún no existe una compañía configurada en la base de datos. Crea tu usuario administrador en <code>/setup</code> y luego vuelve a <code>/mikel</code>.</p>
            <a href="{{ url('/setup') }}" class="mm-btn button-primary">Ir a /setup →</a>
        </div>
    @else
        @php $pendingCount = $approvals->where('status', 'pending_approval')->count(); @endphp
        <nav class="mm-tabs">
            <a href="{{ route('mikel.dashboard', ['tab' => 'proposals']) }}" class="mm-tab {{ $activeTab === 'proposals' ? 'active' : '' }}">01 // Propuestas IA (TwentyCRM)</a>
            <a href="{{ route('mikel.dashboard', ['tab' => 'approvals']) }}" class="mm-tab {{ $activeTab === 'approvals' ? 'active' : '' }}">02 // Aprobaciones ({{ $pendingCount }})</a>
            <a href="{{ route('mikel.dashboard', ['tab' => 'plans']) }}" class="mm-tab {{ $activeTab === 'plans' ? 'active' : '' }}">03 // Planes de Pago ({{ $plans->count() }})</a>
            <a href="{{ route('mikel.dashboard', ['tab' => 'splits']) }}" class="mm-tab {{ $activeTab === 'splits' ? 'active' : '' }}">04 // Split Billing ({{ $splits->count() }})</a>
            <a href="{{ route('mikel.dashboard', ['tab' => 'retainers']) }}" class="mm-tab {{ $activeTab === 'retainers' ? 'active' : '' }}">05 // Retainers &amp; MCP</a>
            <a href="{{ route('mikel.dashboard', ['tab' => 'ops']) }}" class="mm-tab {{ $activeTab === 'ops' ? 'active' : '' }}">06 // Onboarding &amp; Cierre</a>
        </nav>

        {{-- TAB 1: AI PROPOSAL BUILDER --}}
        @if($activeTab === 'proposals')
        <div class="mm-grid-2">
            <div class="mm-cyber-panel">
                <div class="mm-card-title">
                    <span>Generar Propuesta desde Notas de Reunión</span>
                    <span class="mm-pill mm-pill-draft">TwentyCRM / Agente</span>
                </div>
                <form method="POST" action="{{ route('mikel.proposals.generate') }}">
                    @csrf
                    <div class="mm-field">
                        <label>Nombre del Cliente / Empresa</label>
                        <input type="text" name="client_name" required placeholder="Ej. Clínica Dental Caribe" value="{{ old('client_name') }}">
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                        <div class="mm-field">
                            <label>Email de Contacto</label>
                            <input type="email" name="client_email" placeholder="cliente@empresa.com" value="{{ old('client_email') }}">
                        </div>
                        <div class="mm-field">
                            <label>Presupuesto Estimado (USD, opcional)</label>
                            <input type="number" step="0.01" name="budget" placeholder="2500" value="{{ old('budget') }}">
                        </div>
                    </div>
                    <div class="mm-field">
                        <label>Referencia TwentyCRM (opcional)</label>
                        <input type="text" name="crm_reference" placeholder="twenty_note_01J..." value="{{ old('crm_reference') }}">
                    </div>
                    <div class="mm-field">
                        <label>Notas de la Reunión</label>
                        <textarea name="meeting_notes" rows="7" required placeholder="Ej. Reunión con Clínica Dental: quieren manejo de redes sociales con TikTok y reels, correr anuncios en Meta y Google Ads para captar pacientes, una landing page nueva y sesión de fotos de la oficina...">{{ old('meeting_notes') }}</textarea>
                    </div>
                    <button type="submit" class="mm-btn button-primary" style="width:100%;justify-content:center;">⚡ Analizar Notas y Crear Propuesta (Pending Approval)</button>
                </form>
            </div>

            <div>
                <div class="mm-card">
                    <div class="mm-card-title">
                        <span>Catálogo Activo de Mikel Media</span>
                        <span style="font-family:var(--mm-font-mono);font-size:11px;color:var(--mm-teal-bright);">{{ count($catalog) }} servicios</span>
                    </div>
                    <p style="font-size:13px;color:var(--mm-text-muted);margin-bottom:14px;">
                        El agente lee directamente tus <strong>Products</strong> en Invoice Ninja. Cualquier servicio nuevo que añadas en Invoice Ninja se integra automáticamente.
                    </p>
                    <div style="max-height:420px;overflow-y:auto;">
                        <table class="mm-table">
                            <thead><tr><th>Servicio</th><th>Ciclo</th><th style="text-align:right;">Tarifa</th></tr></thead>
                            <tbody>
                                @foreach($catalog as $svc)
                                <tr>
                                    <td>
                                        <strong>{{ $svc['name'] }}</strong><br>
                                        <span style="font-family:var(--mm-font-mono);font-size:10px;color:var(--mm-text-dim);">{{ $svc['product_key'] }}</span>
                                    </td>
                                    <td style="font-family:var(--mm-font-mono);font-size:11px;">{{ $svc['billing_cycle'] }}</td>
                                    <td style="text-align:right;font-family:var(--mm-font-mono);color:var(--mm-teal-bright);">${{ number_format($svc['price'], 2) }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="mm-card">
                    <div class="mm-card-title"><span>Webhook para TwentyCRM</span></div>
                    <p style="font-size:12px;color:var(--mm-text-muted);margin-bottom:10px;">
                        Incluye <code>#propuesta</code> (o la palabra <em>propuesta</em>) en el título o cuerpo de una Nota en TwentyCRM para generar automáticamente una cotización en <strong>Pending Approval</strong> (sin duplicados al editar).
                    </p>
                    <div class="mm-code">POST {{ url('/api/v1/mikel/proposals/from-notes') }}
Operations: note.created, note.updated
Secret (HMAC X-Twenty-Webhook-Signature): {{ config('mikel_media.webhook_secret') ?: '(configurar MIKEL_WEBHOOK_SECRET)' }}</div>
                </div>
            </div>
        </div>
        @endif

        {{-- TAB 2: APPROVAL WORKFLOW --}}
        @if($activeTab === 'approvals')
        <div class="mm-card">
            <div class="mm-card-title">
                <span>Cola de Aprobación (Draft → Pending Approval → Approved)</span>
                <span class="mm-pill mm-pill-pending">{{ $pendingCount }} pendientes</span>
            </div>
            @if($approvals->isEmpty())
                <p style="color:var(--mm-text-muted);font-size:14px;">No hay propuestas en cola todavía. Genera una desde la pestaña <strong>01 // Propuestas IA</strong> o desde el webhook de TwentyCRM.</p>
            @else
                @foreach($approvals as $ap)
                    @php $ent = $ap->resolved_entity; @endphp
                    <div class="mm-cyber-panel" style="margin-bottom:16px;padding:18px;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
                            <div>
                                <span class="mm-pill mm-pill-{{ $ap->status === 'pending_approval' ? 'pending' : ($ap->status === 'approved' ? 'approved' : ($ap->status === 'rejected' ? 'rejected' : 'draft')) }}">
                                    {{ str_replace('_', ' ', $ap->status) }}
                                </span>
                                <span style="font-family:var(--mm-font-mono);font-size:12px;color:var(--mm-teal-bright);margin-left:8px;">
                                    {{ strtoupper($ap->approvable_type) }} {{ $ent?->number ?? '#' . $ap->approvable_id }}
                                </span>
                                <h3 style="margin-top:6px;font-size:18px;">{{ $ent?->client?->name ?? 'Cliente' }} &mdash; ${{ number_format((float) ($ent?->amount ?? 0), 2) }}</h3>
                                <div style="font-family:var(--mm-font-mono);font-size:11px;color:var(--mm-text-dim);">
                                    Origen: {{ $ap->source }} @if($ap->crm_reference) | Ref: {{ $ap->crm_reference }} @endif | {{ $ap->created_at->diffForHumans() }}
                                </div>
                            </div>

                            @php $psLink = data_get($ap->ai_recommendations, 'pitchseal.public_url'); @endphp
                            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                                @if($psLink)
                                    <a href="{{ $psLink }}" target="_blank" rel="noopener" class="mm-btn button-secondary">🔗 Ver en PitchSeal ↗</a>
                                @else
                                    <form method="POST" action="{{ route('mikel.approvals.pitchseal', $ap) }}">
                                        @csrf
                                        <button type="submit" class="mm-btn button-primary">🚀 Publicar en PitchSeal</button>
                                    </form>
                                @endif

                                @if($ap->status !== 'approved')
                                    <form method="POST" action="{{ route('mikel.approvals.approve', $ap) }}">
                                        @csrf
                                        <input type="hidden" name="mark_sent" value="1">
                                        <button type="submit" class="mm-btn button-secondary">✓ Solo Aprobar</button>
                                    </form>
                                    @if($ap->approvable_type === 'quote')
                                    <form method="POST" action="{{ route('mikel.approvals.approve', $ap) }}">
                                        @csrf
                                        <input type="hidden" name="mark_sent" value="1">
                                        <input type="hidden" name="convert_to_invoice" value="1">
                                        <button type="submit" class="mm-btn button-secondary">⚡ Aprobar + Factura</button>
                                    </form>
                                    @endif
                                    <form method="POST" action="{{ route('mikel.approvals.reject', $ap) }}">
                                        @csrf
                                        <button type="submit" class="mm-btn button-danger">✕ Rechazar</button>
                                    </form>
                                @endif
                            </div>
                        </div>

                        @if($ap->ai_rationale)
                        <div style="background:rgba(8,15,29,0.72);border-left:3px solid var(--mm-teal);padding:12px 14px;font-size:13px;white-space:pre-line;color:var(--mm-text-muted);margin-bottom:10px;">
                            <strong style="font-family:var(--mm-font-mono);font-size:11px;color:var(--mm-teal-bright);display:block;margin-bottom:4px;">RAZONAMIENTO DEL AGENTE:</strong>
                            {{ $ap->ai_rationale }}
                        </div>
                        @endif

                        @if($ent && is_array($ent->line_items) && count($ent->line_items))
                        <table class="mm-table">
                            <thead><tr><th>Código</th><th>Servicio / Entregable</th><th style="text-align:right;">Cant.</th><th style="text-align:right;">Subtotal</th></tr></thead>
                            <tbody>
                                @foreach($ent->line_items as $li)
                                <tr>
                                    <td style="font-family:var(--mm-font-mono);font-size:11px;color:var(--mm-teal-bright);">{{ $li->product_key ?? '' }}</td>
                                    <td>{{ Str::limit((string) ($li->notes ?? ''), 120) }}</td>
                                    <td style="text-align:right;">{{ $li->quantity ?? 1 }}</td>
                                    <td style="text-align:right;font-family:var(--mm-font-mono);">${{ number_format((float) ($li->line_total ?? 0), 2) }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @endif
                    </div>
                @endforeach
            @endif
        </div>
        @endif

        {{-- TAB 3: PAYMENT PLANS --}}
        @if($activeTab === 'plans')
        <div class="mm-grid-2">
            <div class="mm-cyber-panel">
                <div class="mm-card-title"><span>Crear Plan de Pago en Cuotas</span></div>
                <form method="POST" action="{{ route('mikel.plans.store') }}">
                    @csrf
                    <div class="mm-field">
                        <label>Factura</label>
                        <select name="invoice_id" required>
                            @forelse($invoices as $inv)
                                <option value="{{ $inv->id }}">{{ $inv->number ?: '#' . $inv->id }} — {{ $inv->client?->name }} (${{ number_format((float) $inv->amount, 2) }})</option>
                            @empty
                                <option value="">No hay facturas todavía (aprueba y convierte una propuesta)</option>
                            @endforelse
                        </select>
                    </div>
                    <div class="mm-field">
                        <label>Plantilla de Cuotas</label>
                        <select name="template" required>
                            <option value="50_50">50% Inicio / 50% Entrega (30 días)</option>
                            <option value="30_40_30">30% Arranque / 40% Producción / 30% Entrega</option>
                            <option value="monthly_3">3 Cuotas Mensuales Iguales</option>
                            <option value="monthly_6">6 Cuotas Mensuales Iguales</option>
                        </select>
                    </div>
                    <div class="mm-field">
                        <label>Fecha Primera Cuota</label>
                        <input type="date" name="start_date" value="{{ now()->format('Y-m-d') }}">
                    </div>
                    <button type="submit" class="mm-btn button-primary" style="width:100%;justify-content:center;" @if($invoices->isEmpty()) disabled @endif>⚡ Generar Calendario de Cuotas</button>
                </form>
            </div>

            <div class="mm-card">
                <div class="mm-card-title"><span>Planes Activos</span></div>
                @forelse($plans as $plan)
                    <div style="border:1px solid var(--mm-border);padding:14px;margin-bottom:14px;background:rgba(8,15,29,0.55);">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                            <div>
                                <strong>{{ $plan->name }}</strong>
                                <div style="font-family:var(--mm-font-mono);font-size:11px;color:var(--mm-text-muted);">
                                    Total: ${{ number_format($plan->total_amount, 2) }} | Pagado: ${{ number_format($plan->paidAmount(), 2) }}
                                </div>
                            </div>
                            <span class="mm-pill mm-pill-{{ $plan->status === 'completed' ? 'paid' : 'draft' }}">{{ $plan->status }}</span>
                        </div>
                        <table class="mm-table">
                            <thead><tr><th>Cuota</th><th>Vence</th><th style="text-align:right;">Monto</th><th>Estado</th><th></th></tr></thead>
                            <tbody>
                                @foreach($plan->installments as $inst)
                                <tr>
                                    <td>{{ $inst->label }}</td>
                                    <td style="font-family:var(--mm-font-mono);">{{ $inst->due_date->format('Y-m-d') }}</td>
                                    <td style="text-align:right;font-family:var(--mm-font-mono);">${{ number_format($inst->amount, 2) }}</td>
                                    <td><span class="mm-pill mm-pill-{{ $inst->status === 'paid' ? 'paid' : ($inst->status === 'overdue' ? 'rejected' : 'pending') }}">{{ $inst->status }}</span></td>
                                    <td style="text-align:right;">
                                        @if($inst->status !== 'paid')
                                        <form method="POST" action="{{ route('mikel.plans.pay', $inst) }}">
                                            @csrf
                                            <button type="submit" class="mm-btn button-secondary" style="padding:4px 10px;font-size:11px;">✓ Marcar Pagada</button>
                                        </form>
                                        @endif
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @empty
                    <p style="color:var(--mm-text-muted);font-size:14px;">Aún no has creado planes de pago.</p>
                @endforelse
            </div>
        </div>
        @endif

        {{-- TAB 4: SPLIT BILLING --}}
        @if($activeTab === 'splits')
        <div class="mm-grid-2">
            <div class="mm-cyber-panel">
                <div class="mm-card-title"><span>Dividir Factura entre Múltiples Pagadores</span></div>
                <form method="POST" action="{{ route('mikel.splits.store') }}">
                    @csrf
                    <div class="mm-field">
                        <label>Factura Maestra</label>
                        <select name="invoice_id" required>
                            @forelse($invoices as $inv)
                                <option value="{{ $inv->id }}">{{ $inv->number ?: '#' . $inv->id }} — {{ $inv->client?->name }} (${{ number_format((float) $inv->amount, 2) }})</option>
                            @empty
                                <option value="">No hay facturas todavía</option>
                            @endforelse
                        </select>
                    </div>
                    <div class="mm-field">
                        <label>Modo de División</label>
                        <select name="split_mode">
                            <option value="percentage">Por Porcentaje (debe sumar 100%)</option>
                            <option value="fixed">Por Monto Fijo (debe sumar el total)</option>
                        </select>
                    </div>
                    <div style="display:grid;grid-template-columns:1.5fr 1fr;gap:10px;">
                        <div class="mm-field">
                            <label>Pagador 1</label>
                            <select name="client_1" required>@foreach($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
                        </div>
                        <div class="mm-field">
                            <label>Parte 1 (% o $)</label>
                            <input type="number" step="0.01" name="share_1" value="50" required>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1.5fr 1fr;gap:10px;">
                        <div class="mm-field">
                            <label>Pagador 2</label>
                            <select name="client_2" required>@foreach($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
                        </div>
                        <div class="mm-field">
                            <label>Parte 2 (% o $)</label>
                            <input type="number" step="0.01" name="share_2" value="50" required>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1.5fr 1fr;gap:10px;">
                        <div class="mm-field">
                            <label>Pagador 3 (opcional)</label>
                            <select name="client_3"><option value="">— Ninguno —</option>@foreach($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
                        </div>
                        <div class="mm-field">
                            <label>Parte 3 (opcional)</label>
                            <input type="number" step="0.01" name="share_3" placeholder="0">
                        </div>
                    </div>
                    <button type="submit" class="mm-btn button-primary" style="width:100%;justify-content:center;" @if($invoices->isEmpty() || $clients->isEmpty()) disabled @endif>⚡ Dividir y Generar Facturas Hijas</button>
                </form>
            </div>

            <div class="mm-card">
                <div class="mm-card-title"><span>Split Bills Activos</span></div>
                @forelse($splits as $sb)
                    @php $sum = $sb->computed_summary; @endphp
                    <div style="border:1px solid var(--mm-border);padding:14px;margin-bottom:14px;background:rgba(8,15,29,0.55);">
                        <div style="display:flex;justify-content:space-between;align-items:center;">
                            <strong>{{ $sb->title }}</strong>
                            <span style="font-family:var(--mm-font-mono);color:var(--mm-teal-bright);">{{ $sum['progress_percent'] }}% cobrado</span>
                        </div>
                        <div class="mm-progress"><div class="mm-progress-fill" style="width: {{ $sum['progress_percent'] }}%;"></div></div>
                        <table class="mm-table" style="margin-top:10px;">
                            <thead><tr><th>Pagador</th><th>%</th><th style="text-align:right;">Monto</th><th>Factura Hija</th></tr></thead>
                            <tbody>
                                @foreach($sb->allocations as $al)
                                <tr>
                                    <td>{{ $al->client?->name ?? '#' . $al->client_id }}</td>
                                    <td style="font-family:var(--mm-font-mono);">{{ number_format((float) $al->percentage, 1) }}%</td>
                                    <td style="text-align:right;font-family:var(--mm-font-mono);">${{ number_format($al->amount, 2) }}</td>
                                    <td style="font-family:var(--mm-font-mono);color:var(--mm-teal-bright);">{{ $al->childInvoice?->number ?? 'Pendiente' }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @empty
                    <p style="color:var(--mm-text-muted);font-size:14px;">Aún no hay facturas divididas.</p>
                @endforelse
            </div>
        </div>
        @endif

        {{-- TAB 5: RETAINERS & MCP --}}
        @if($activeTab === 'retainers')
        <div class="mm-grid-2">
            <div class="mm-card">
                <div class="mm-card-title"><span>Anticipos, Créditos y Alertas Evergreen</span></div>
                <p style="font-size:13px;color:var(--mm-text-muted);margin-bottom:14px;">
                    Invoice Ninja gestiona anticipos vía <strong>Credits</strong> y depósitos vía <strong>Partial</strong>. Aquí configuras alertas tipo <em>Evergreen Retainer</em> cuando el saldo a favor de un cliente baja de un umbral mínimo.
                </p>
                <form method="POST" action="{{ route('mikel.retainers.upsert') }}" style="display:grid;grid-template-columns:1.5fr 1fr auto;gap:10px;align-items:end;margin-bottom:16px;">
                    @csrf
                    <div class="mm-field" style="margin-bottom:0;">
                        <label>Cliente</label>
                        <select name="client_id" required>@foreach($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
                    </div>
                    <div class="mm-field" style="margin-bottom:0;">
                        <label>Umbral Mínimo ($)</label>
                        <input type="number" step="0.01" name="min_balance" value="250" required>
                    </div>
                    <button type="submit" class="mm-btn button-primary">Guardar Alerta</button>
                </form>

                <table class="mm-table">
                    <thead><tr><th>Cliente</th><th style="text-align:right;">Saldo Crédito</th><th style="text-align:right;">Mínimo</th><th>Estado</th></tr></thead>
                    <tbody>
                        @foreach($retainerRows as $r)
                        <tr>
                            <td>{{ $r['client_name'] }}</td>
                            <td style="text-align:right;font-family:var(--mm-font-mono);">${{ number_format($r['credit_balance'], 2) }}</td>
                            <td style="text-align:right;font-family:var(--mm-font-mono);">${{ number_format($r['min_balance'], 2) }}</td>
                            <td>
                                @if($r['needs_replenishment'])
                                    <span class="mm-pill mm-pill-pending">Recargar +${{ number_format($r['recommended_top_up'], 2) }}</span>
                                @elseif($r['evergreen_enabled'])
                                    <span class="mm-pill mm-pill-approved">Saludable</span>
                                @else
                                    <span class="mm-pill mm-pill-draft">Sin alerta</span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mm-cyber-panel">
                <div class="mm-card-title"><span>Conexión MCP Nativa para Agentes</span></div>
                <p style="font-size:13px;color:var(--mm-text-muted);margin-bottom:12px;">
                    Tu instancia ya expone el servidor MCP nativo de Invoice Ninja para que tu agente de IA (Claude, Cursor, n8n, Antigravity) consulte productos, clientes y genere propuestas:
                </p>
                <div class="mm-code">{
  "mcpServers": {
    "mikel-media-billing": {
      "url": "{{ url('/api/v1/mcp') }}",
      "headers": {
        "X-API-TOKEN": "<TU_COMPANY_API_TOKEN>",
        "Accept": "application/json, text/event-stream"
      }
    }
  }
}</div>
                <div style="margin-top:16px;font-size:13px;color:var(--mm-text-muted);">
                    <strong>Webhook directo TwentyCRM → Propuesta IA:</strong>
                </div>
                <div class="mm-code" style="margin-top:8px;">curl -X POST {{ url('/api/v1/mikel/proposals/from-notes') }} \
  -H "Content-Type: application/json" \
  -H "X-MIKEL-WEBHOOK-SECRET: {{ config('mikel_media.webhook_secret') }}" \
  -d '{
    "eventName": "note.created",
    "record": {
      "id": "twenty-note-001",
      "title": "Reunión Discovery — Cliente Demo",
      "company": { "name": "Cliente Demo LLC" },
      "bodyV2": { "markdown": "Quieren redes sociales con TikTok y reels, Meta + Google Ads, landing page y sesión de fotos." }
    }
  }'</div>
            </div>
        </div>
        @endif

        {{-- TAB 6: ONBOARDING & PROJECT CLOSEOUT --}}
        @if($activeTab === 'ops')
        <div class="mm-grid-2">
            <div class="mm-card">
                <div class="mm-card-title">
                    <span>Arranque de Cliente (Post-Pago)</span>
                    <span class="mm-pill mm-pill-approved">Auto en PaymentWasCreated</span>
                </div>
                <p style="font-size:13px;color:var(--mm-text-muted);margin-bottom:14px;">
                    Cada pago recibido registra el cobro en <strong>TwentyCRM</strong>, sube clientes de Social Media / Contenido / Reels a <strong>Review</strong> y crea proyectos por Milestones (Kick-Off → M1 → M2 → M3 → Cierre/Case Study) en <strong>TaskView</strong>. También puedes dispararlo manual aquí (ej. ATH Móvil / transferencia):
                </p>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">
                    <span class="mm-pill {{ config('mikel_media.twenty.api_key') ? 'mm-pill-approved' : 'mm-pill-pending' }}">TwentyCRM: {{ config('mikel_media.twenty.api_key') ? 'ON' : 'FALTA KEY' }}</span>
                    <span class="mm-pill {{ config('mikel_media.review.hook_secret') ? 'mm-pill-approved' : 'mm-pill-pending' }}">Review Hook: {{ config('mikel_media.review.hook_secret') ? 'ON' : 'FALTA SECRET' }}</span>
                    <span class="mm-pill {{ config('mikel_media.taskview.api_key') ? 'mm-pill-approved' : 'mm-pill-pending' }}">TaskView API: {{ config('mikel_media.taskview.api_key') ? 'ON' : 'FALTA KEY' }}</span>
                </div>
                <form method="POST" action="{{ route('mikel.onboarding.trigger') }}">
                    @csrf
                    <div class="mm-field">
                        <label>Seleccionar Factura para Onboarding / Sync CRM</label>
                        <select name="invoice_id" required>
                            @foreach($invoices as $inv)
                                <option value="{{ $inv->id }}">{{ $inv->number }} — {{ $inv->client?->name ?? 'Cliente' }} (${{ number_format((float) $inv->amount, 2) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="mm-btn button-primary" style="width:100%;justify-content:center;" @if($invoices->isEmpty()) disabled @endif>🚀 Ejecutar Onboarding (CRM + Review / TaskView + Kick-Off)</button>
                </form>
            </div>

            <div class="mm-cyber-panel">
                <div class="mm-card-title">
                    <span>Cierre de Proyecto, Case Study &amp; Exit</span>
                    <span class="mm-pill mm-pill-draft">Lista 05</span>
                </div>
                <form method="POST" action="{{ route('mikel.projects.closeout') }}">
                    @csrf
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div class="mm-field">
                            <label>Cliente / Empresa</label>
                            <input type="text" name="client_name" required placeholder="Ej. Clínica Dental Caribe">
                        </div>
                        <div class="mm-field">
                            <label>Nombre del Proyecto</label>
                            <input type="text" name="project_title" required placeholder="Ej. Web Pro + Embudo Leads">
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div class="mm-field">
                            <label>Contacto</label>
                            <input type="text" name="contact_name" placeholder="Nombre del contacto">
                        </div>
                        <div class="mm-field">
                            <label>Email del Cliente</label>
                            <input type="email" name="contact_email" placeholder="cliente@empresa.com">
                        </div>
                    </div>
                    <div class="mm-field">
                        <label>Case Study — 1. Punto de partida (Antes)</label>
                        <textarea name="case_study_problem" rows="2" placeholder="Situación inicial o cuello de botella..."></textarea>
                    </div>
                    <div class="mm-field">
                        <label>Case Study — 2. Qué construimos</label>
                        <textarea name="case_study_solution" rows="2" placeholder="Entregables, automatizaciones o sistema implementado..."></textarea>
                    </div>
                    <div class="mm-field">
                        <label>Case Study — 3. Resultados / Métricas</label>
                        <textarea name="case_study_results" rows="2" placeholder="Resultados medibles o testimonio..."></textarea>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div class="mm-field">
                            <label>Decisión post-proyecto</label>
                            <select name="outcome">
                                <option value="closed">Cerrado (crear tarea reconexión 60d en CRM)</option>
                                <option value="renew">Renovación / Retainer (abrir Oportunidad NEW)</option>
                                <option value="upsell">Fase 2 / Upsell (abrir Oportunidad NEW)</option>
                            </select>
                        </div>
                        <div class="mm-field">
                            <label>Monto estimado renovación (opcional)</label>
                            <input type="number" step="0.01" name="renewal_amount" placeholder="1150">
                        </div>
                    </div>
                    <div class="mm-field" style="display:flex;align-items:center;gap:8px;">
                        <input type="checkbox" id="send_client_email" name="send_client_email" value="1" style="width:auto;">
                        <label for="send_client_email" style="margin:0;cursor:pointer;">Enviar ahora email de Exit Interview (Cal.com) + Google Review al cliente</label>
                    </div>
                    <button type="submit" class="mm-btn button-primary" style="width:100%;justify-content:center;">🏁 Registrar Cierre &amp; Case Study en TwentyCRM</button>
                </form>
            </div>
        </div>
        @endif
    @endif
</div>
</body>
</html>
