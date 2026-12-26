<?php

namespace App\MikelMedia\Http\Controllers;

use App\Factory\InvoiceFactory;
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
use App\MikelMedia\Services\ServiceCatalogSeederService;
use App\MikelMedia\Services\SplitBillingService;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quote;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class MikelControlCenterController extends Controller
{
    public function __construct(
        private readonly AiProposalEngineService $proposalEngine,
        private readonly ApprovalWorkflowService $approvalWorkflow,
        private readonly PaymentPlanService $paymentPlans,
        private readonly SplitBillingService $splitBilling,
        private readonly RetainerMonitorService $retainers,
        private readonly ServiceCatalogSeederService $seeder,
        private readonly PitchSealBridgeService $pitchSeal,
        private readonly ClientOnboardingService $onboarding,
    ) {
    }

    public function showLogin(): View|RedirectResponse
    {
        if (app()->environment('local', 'testing') || Auth::check()) {
            return redirect()->route('mikel.dashboard');
        }

        return view('mikel.login');
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (Auth::attempt($credentials, true)) {
            $request->session()->regenerate();
            return redirect()->intended(route('mikel.dashboard'));
        }

        return back()
            ->withErrors(['email' => 'Credenciales inválidas. Usa el mismo correo y contraseña de tu cuenta de Invoice Ninja.'])
            ->onlyInput('email');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('mikel.login');
    }

    public function index(Request $request): View|RedirectResponse
    {
        if ($redirect = $this->authorizeConsoleAccess($request)) {
            return $redirect;
        }
        $company = Company::withoutGlobalScopes()->first();

        $activeTab = $request->query('tab', 'proposals');
        $catalog = $company ? $this->proposalEngine->loadCatalog($company) : config('mikel_media.services', []);

        $approvals = $company
            ? Approval::where('company_id', $company->id)->orderByDesc('created_at')->get()->map(function (Approval $a) {
                $a->setAttribute('resolved_entity', $a->resolveEntity());
                return $a;
            })
            : collect();

        $invoices = $company
            ? Invoice::withoutGlobalScopes()->with('client')->where('company_id', $company->id)->where('is_deleted', false)->orderByDesc('id')->limit(50)->get()
            : collect();

        $clients = $company
            ? Client::withoutGlobalScopes()->where('company_id', $company->id)->where('is_deleted', false)->orderBy('name')->get()
            : collect();

        $plans = $company
            ? PaymentPlan::with(['installments', 'invoice.client'])->where('company_id', $company->id)->orderByDesc('created_at')->get()
            : collect();

        $splits = $company
            ? SplitBill::with(['allocations.client', 'allocations.childInvoice', 'sourceInvoice'])->where('company_id', $company->id)->orderByDesc('created_at')->get()->map(function (SplitBill $sb) {
                $sb->setAttribute('computed_summary', $this->splitBilling->computeSummary($sb));
                return $sb;
            })
            : collect();

        $retainerRows = $company ? $this->retainers->getClientRetainerStatus($company->id) : [];

        return view('mikel.dashboard', compact(
            'company',
            'activeTab',
            'catalog',
            'approvals',
            'invoices',
            'clients',
            'plans',
            'splits',
            'retainerRows'
        ));
    }

    public function generateProposal(Request $request): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);

        $validated = $request->validate([
            'client_name' => ['required', 'string', 'max:180'],
            'client_email' => ['nullable', 'email'],
            'meeting_notes' => ['required', 'string', 'min:10'],
            'budget' => ['nullable', 'numeric'],
            'crm_reference' => ['nullable', 'string', 'max:120'],
        ]);

        $validated['source'] = $request->input('source', 'twenty_crm');
        $result = $this->proposalEngine->generateProposalFromNotes($company, $userId, $validated);

        return redirect()
            ->route('mikel.dashboard', ['tab' => 'approvals'])
            ->with('mm_success', "Propuesta {$result['quote']->number} (\${$result['quote']->amount}) generada y puesta en Pending Approval.");
    }

    public function approve(Request $request, Approval $approval): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);

        $this->approvalWorkflow->approve(
            $approval,
            $userId,
            $request->input('review_notes'),
            $request->boolean('mark_sent', false)
        );

        // Optionally convert approved Quote straight into an Invoice so Payment Plans / Split Billing can attach immediately
        if ($request->boolean('convert_to_invoice', false) && $approval->approvable_type === 'quote') {
            $quote = Quote::withoutGlobalScopes()->find($approval->approvable_id);
            if ($quote && !$quote->invoice_id) {
                $invoice = InvoiceFactory::create($company->id, $userId);
                $invoice->client_id = $quote->client_id;
                $invoice->number = str_replace('MM-Q-', 'MM-INV-', (string) $quote->number);
                $invoice->date = now()->format('Y-m-d');
                $invoice->due_date = now()->addDays(15)->format('Y-m-d');
                $invoice->line_items = $quote->line_items;
                $invoice->amount = $quote->amount;
                $invoice->balance = $quote->amount;
                $invoice->public_notes = $quote->public_notes;
                $invoice->terms = $quote->terms;
                $invoice->save();

                $quote->invoice_id = $invoice->id;
                $quote->status_id = Quote::STATUS_CONVERTED;
                $quote->save();

                return redirect()
                    ->route('mikel.dashboard', ['tab' => 'plans'])
                    ->with('mm_success', "Propuesta aprobada y convertida a Factura {$invoice->number} (\${$invoice->amount}). Ya puedes asignarle Plan de Pago o Split Billing.");
            }
        }

        return redirect()
            ->route('mikel.dashboard', ['tab' => 'approvals'])
            ->with('mm_success', 'Propuesta aprobada correctamente.');
    }

    public function reject(Request $request, Approval $approval): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);

        $this->approvalWorkflow->reject($approval, $userId, $request->input('reason', 'Requiere ajuste de alcance/tarifas.'));

        return redirect()
            ->route('mikel.dashboard', ['tab' => 'approvals'])
            ->with('mm_success', 'Propuesta marcada como rechazada para revisión.');
    }

    public function publishPitchSeal(Request $request, Approval $approval): RedirectResponse
    {
        if ($redirect = $this->authorizeConsoleAccess($request)) {
            return $redirect;
        }
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);

        try {
            $res = $this->pitchSeal->publishApproval(
                $approval,
                $userId,
                $request->boolean('email_client', false)
            );
            $extra = $res['emailed'] ? ' y enviada por correo al cliente' : '';
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'approvals'])
                ->with('mm_success', "Propuesta publicada en PitchSeal{$extra}: {$res['public_url']}");
        } catch (\Throwable $e) {
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'approvals'])
                ->with('mm_error', 'Error publicando en PitchSeal: ' . $e->getMessage());
        }
    }

    public function storePaymentPlan(Request $request): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $validated = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'template' => ['required', 'string', 'in:50_50,30_40_30,monthly_3,monthly_6'],
            'start_date' => ['nullable', 'date'],
        ]);

        $invoice = Invoice::withoutGlobalScopes()->findOrFail($validated['invoice_id']);

        try {
            $plan = $this->paymentPlans->createForInvoice($invoice, $validated['template'], $validated['start_date'] ?? null);
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'plans'])
                ->with('mm_success', "Plan de pago '{$plan->name}' creado con {$plan->installments_count} cuotas (partial sincronizado).");
        } catch (DomainException $e) {
            return redirect()->route('mikel.dashboard', ['tab' => 'plans'])->with('mm_error', $e->getMessage());
        }
    }

    public function payInstallment(Request $request, PaymentPlanInstallment $installment): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $this->paymentPlans->markInstallmentPaid($installment);

        return redirect()
            ->route('mikel.dashboard', ['tab' => 'plans'])
            ->with('mm_success', "Cuota #{$installment->sequence} marcada como pagada.");
    }

    public function storeSplitBill(Request $request): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);

        $validated = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'split_mode' => ['required', 'in:percentage,fixed'],
            'client_1' => ['required', 'integer'],
            'share_1' => ['required', 'numeric', 'min:0.01'],
            'client_2' => ['required', 'integer'],
            'share_2' => ['required', 'numeric', 'min:0.01'],
            'client_3' => ['nullable', 'integer'],
            'share_3' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        $invoice = Invoice::withoutGlobalScopes()->findOrFail($validated['invoice_id']);
        $key = $validated['split_mode'] === 'percentage' ? 'percentage' : 'amount';

        $allocations = [
            ['client_id' => (int) $validated['client_1'], $key => (float) $validated['share_1']],
            ['client_id' => (int) $validated['client_2'], $key => (float) $validated['share_2']],
        ];
        if (!empty($validated['client_3']) && !empty($validated['share_3'])) {
            $allocations[] = ['client_id' => (int) $validated['client_3'], $key => (float) $validated['share_3']];
        }

        try {
            $split = $this->splitBilling->createSplitBill($invoice, $userId, $validated['split_mode'], $allocations, null, true);
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'splits'])
                ->with('mm_success', "Split Billing '{$split->title}' creado con {$split->allocations->count()} facturas hijas generadas.");
        } catch (DomainException $e) {
            return redirect()->route('mikel.dashboard', ['tab' => 'splits'])->with('mm_error', $e->getMessage());
        }
    }

    public function upsertRetainer(Request $request): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $company = Company::withoutGlobalScopes()->firstOrFail();

        $validated = $request->validate([
            'client_id' => ['required', 'integer'],
            'min_balance' => ['required', 'numeric', 'min:0'],
        ]);

        $this->retainers->upsertAlert($company->id, (int) $validated['client_id'], (float) $validated['min_balance'], true);

        return redirect()
            ->route('mikel.dashboard', ['tab' => 'retainers'])
            ->with('mm_success', 'Umbral Evergreen Retainer actualizado.');
    }

    public function triggerOnboarding(Request $request): RedirectResponse
    {
        if ($redirect = $this->authorizeConsoleAccess($request)) {
            return $redirect;
        }
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $validated = $request->validate([
            'invoice_id' => ['required', 'integer'],
        ]);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($validated['invoice_id']);

        try {
            $res = $this->onboarding->triggerOnboardingForInvoice($invoice);
            $summary = "Onboarding ejecutado ({$res['track']}): CRM=" . ($res['crm']['status'] ?? 'n/a')
                . ', Review=' . ($res['review']['status'] ?? 'n/a')
                . ', TaskView=' . ($res['taskview']['status'] ?? 'n/a');
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'ops'])
                ->with('mm_success', $summary);
        } catch (\Throwable $e) {
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'ops'])
                ->with('mm_error', 'Error ejecutando onboarding: ' . $e->getMessage());
        }
    }

    public function projectCloseout(Request $request): RedirectResponse
    {
        if ($redirect = $this->authorizeConsoleAccess($request)) {
            return $redirect;
        }

        $validated = $request->validate([
            'client_name' => ['required', 'string', 'max:180'],
            'contact_name' => ['nullable', 'string', 'max:140'],
            'contact_email' => ['nullable', 'email'],
            'project_title' => ['required', 'string', 'max:200'],
            'case_study_problem' => ['nullable', 'string'],
            'case_study_solution' => ['nullable', 'string'],
            'case_study_results' => ['nullable', 'string'],
            'outcome' => ['required', 'in:closed,renew,upsell'],
            'renewal_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        $validated['send_client_email'] = $request->boolean('send_client_email', false);

        try {
            $res = $this->onboarding->triggerProjectCloseout($validated);
            $extra = !empty($res['emailed_client']) ? ' + email Exit Interview enviado' : '';
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'ops'])
                ->with('mm_success', "Cierre de proyecto & Case Study guardado en TwentyCRM{$extra}.");
        } catch (\Throwable $e) {
            return redirect()
                ->route('mikel.dashboard', ['tab' => 'ops'])
                ->with('mm_error', 'Error registrando cierre de proyecto: ' . $e->getMessage());
        }
    }

    public function seedCatalog(Request $request): RedirectResponse
    {
        $this->authorizeConsoleAccess($request);
        $company = Company::withoutGlobalScopes()->firstOrFail();
        $userId = (int) ($company->owner()?->id ?? 1);
        $stats = $this->seeder->seedForCompany($company, $userId, false);

        return redirect()
            ->route('mikel.dashboard', ['tab' => 'proposals'])
            ->with('mm_success', "Catálogo Mikel Media sincronizado: {$stats['created']} creados, {$stats['skipped']} existentes.");
    }

    private function authorizeConsoleAccess(Request $request): ?RedirectResponse
    {
        if (app()->environment('local', 'testing')) {
            return null;
        }

        if (Auth::check()) {
            return null;
        }

        $expected = (string) config('mikel_media.webhook_secret', '');
        $provided = (string) ($request->header('X-MIKEL-WEBHOOK-SECRET') ?: $request->cookie('mm_console_token', ''));
        if ($expected !== '' && hash_equals($expected, $provided)) {
            return null;
        }

        if ($request->isMethod('GET')) {
            return redirect()->route('mikel.login');
        }

        abort(403, 'Authentication required for Mikel Media Control Center in production.');
    }
}
