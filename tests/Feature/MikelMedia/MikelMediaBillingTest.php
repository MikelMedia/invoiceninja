<?php

namespace Tests\Feature\MikelMedia;

use App\Factory\ClientFactory;
use App\Factory\InvoiceFactory;
use App\MikelMedia\Models\Approval;
use App\MikelMedia\Services\AiProposalEngineService;
use App\MikelMedia\Services\ApprovalWorkflowService;
use App\MikelMedia\Services\PaymentPlanService;
use App\MikelMedia\Services\RetainerMonitorService;
use App\MikelMedia\Services\ServiceCatalogSeederService;
use App\MikelMedia\Services\SplitBillingService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Credit;
use App\Models\Product;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MikelMediaBillingTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $account = new Account();
        $account->key = Str::random(32);
        $account->save();

        $this->company = new Company();
        $this->company->account_id = $account->id;
        $this->company->company_key = Str::random(32);
        $this->company->settings = \App\DataMapper\CompanySettings::defaults();
        $this->company->save();

        $this->user = new User();
        $this->user->account_id = $account->id;
        $this->user->first_name = 'Mikel';
        $this->user->last_name = 'Martinez';
        $this->user->email = 'mikel+' . Str::random(6) . '@mikel.media';
        $this->user->password = bcrypt('secret1234');
        $this->user->save();
    }

    public function test_catalog_seeder_and_twentycrm_ai_proposal_creates_pending_approval_quote(): void
    {
        $seeder = app(ServiceCatalogSeederService::class);
        $stats = $seeder->seedForCompany($this->company, $this->user->id);
        $this->assertGreaterThanOrEqual(10, $stats['created']);

        $engine = app(AiProposalEngineService::class);
        $workflow = app(ApprovalWorkflowService::class);

        $twentyPayload = [
            'eventName' => 'note.created',
            'record' => [
                'id' => 'twenty-note-999',
                'title' => 'Discovery Call — Clínica Dental Caribe',
                'company' => ['name' => 'Clínica Dental Caribe'],
                'person' => [
                    'name' => ['firstName' => 'Sofía', 'lastName' => 'Ramos'],
                    'emails' => ['primaryEmail' => 'sofia@dentalcaribe.test'],
                ],
                'bodyV2' => [
                    'markdown' => 'Quieren manejo de redes sociales con TikTok y reels, pauta en Meta y Google Ads, una landing page nueva y sesión de fotos del equipo.',
                ],
            ],
        ];

        $result = $engine->generateProposalFromNotes($this->company, $this->user->id, $twentyPayload);

        $this->assertEquals(Approval::STATUS_PENDING, $result['approval']->status);
        $this->assertEquals('twenty_crm', $result['approval']->source);
        $this->assertFalse($workflow->canSendToClient('quote', $result['quote']->id));

        // Verify bundle rule bonified MM-ADS-SETUP ($350 -> $0)
        $setupItem = collect($result['quote']->line_items)->firstWhere('product_key', 'MM-ADS-SETUP');
        $this->assertNotNull($setupItem);
        $this->assertEquals(0.0, (float) $setupItem->cost);

        // Verify expected services matched
        $keys = collect($result['quote']->line_items)->pluck('product_key')->all();
        $this->assertContains('MM-SOCIAL-CRECIMIENTO', $keys);
        $this->assertContains('MM-ADS-OMNICHANNEL', $keys);
        $this->assertContains('MM-WEB-LANDING', $keys);
        $this->assertContains('MM-FOTO-SESION', $keys);

        // Approve workflow transitions cleanly and unlocks sending
        $approved = $workflow->approve($result['approval'], $this->user->id, 'Aprobado por Mikel', true);
        $this->assertEquals(Approval::STATUS_APPROVED, $approved->status);
        $this->assertTrue($workflow->canSendToClient('quote', $result['quote']->id));
    }

    public function test_payment_plan_installments_round_accurately_and_sync_invoice_partial(): void
    {
        $client = ClientFactory::create($this->company->id, $this->user->id);
        $client->name = 'Cliente Plan Cuotas';
        $client->save();

        $invoice = InvoiceFactory::create($this->company->id, $this->user->id);
        $invoice->client_id = $client->id;
        $invoice->number = 'MM-TEST-PP-1';
        $invoice->amount = 1000.00;
        $invoice->balance = 1000.00;
        $invoice->save();

        $plans = app(PaymentPlanService::class);
        $plan = $plans->createForInvoice($invoice, 'monthly_3', '2026-12-20');

        $this->assertCount(3, $plan->installments);
        $this->assertEquals(1000.00, round($plan->installments->sum('amount'), 2));

        // Invoice partial synced to installment #1 ($333.33)
        $invoice->refresh();
        $this->assertEquals(333.33, (float) $invoice->partial);

        // Marking installment #1 paid advances partial to installment #2
        $plans->markInstallmentPaid($plan->installments[0]);
        $invoice->refresh();
        $this->assertEquals(333.33, (float) $invoice->partial);

        // Marking remaining 2 installments paid completes the plan
        $plans->markInstallmentPaid($plan->installments[1]);
        $finalPlan = $plans->markInstallmentPaid($plan->installments[2]);
        $this->assertEquals('completed', $finalPlan->status);
    }

    public function test_split_billing_validates_percentages_and_generates_child_invoices(): void
    {
        $c1 = ClientFactory::create($this->company->id, $this->user->id);
        $c1->name = 'Socio A LLC';
        $c1->save();

        $c2 = ClientFactory::create($this->company->id, $this->user->id);
        $c2->name = 'Socio B Corp';
        $c2->save();

        $master = InvoiceFactory::create($this->company->id, $this->user->id);
        $master->client_id = $c1->id;
        $master->number = 'MM-MASTER-01';
        $master->amount = 2000.00;
        $master->balance = 2000.00;
        $master->save();

        $splitter = app(SplitBillingService::class);

        // Invalid percentage sum must fail
        try {
            $splitter->createSplitBill($master, $this->user->id, 'percentage', [
                ['client_id' => $c1->id, 'percentage' => 50],
                ['client_id' => $c2->id, 'percentage' => 40],
            ]);
            $this->fail('Expected DomainException for invalid split percentage total.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('100%', $e->getMessage());
        }

        // Valid 60/40 split generates 2 linked child invoices ($1200 + $800)
        $split = $splitter->createSplitBill($master, $this->user->id, 'percentage', [
            ['client_id' => $c1->id, 'percentage' => 60],
            ['client_id' => $c2->id, 'percentage' => 40],
        ]);

        $this->assertCount(2, $split->allocations);
        $this->assertEquals(1200.00, $split->allocations[0]->amount);
        $this->assertEquals(800.00, $split->allocations[1]->amount);
        $this->assertNotNull($split->allocations[0]->child_invoice_id);
        $this->assertNotNull($split->allocations[1]->child_invoice_id);

        $summary = $splitter->computeSummary($split);
        $this->assertEquals(2000.00, $summary['total_amount']);
        $this->assertEquals(0.0, $summary['progress_percent']);
    }

    public function test_evergreen_retainer_monitor_flags_low_credit_balance(): void
    {
        $client = ClientFactory::create($this->company->id, $this->user->id);
        $client->name = 'Retainer Client';
        $client->save();

        $monitor = app(RetainerMonitorService::class);
        $monitor->upsertAlert($this->company->id, $client->id, 500.00, true);

        $rows = $monitor->getClientRetainerStatus($this->company->id);
        $entry = collect($rows)->firstWhere('client_id', $client->id);

        $this->assertNotNull($entry);
        $this->assertTrue($entry['needs_replenishment']);
        $this->assertEquals(500.00, $entry['recommended_top_up']);
    }

    public function test_omniroute_provider_calls_custom_base_url_and_creates_pending_quote(): void
    {
        app(ServiceCatalogSeederService::class)->seedForCompany($this->company, $this->user->id);

        config()->set('mikel_media.ai.provider', 'omniroute');
        config()->set('mikel_media.ai.base_url', 'http://omniroute.local:20128/v1');
        config()->set('mikel_media.ai.model', 'mikel-proposals-combo');
        config()->set('mikel_media.ai.api_key', 'or_test_key_123');

        Http::fake([
            'http://omniroute.local:20128/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'summary' => 'Propuesta OmniRoute para Restaurante La Bahía.',
                            'rationale' => 'Combinación de Plan Crecimiento + Meta Ads + Fotografía.',
                            'recommended_payment_template' => '50_50',
                            'selected_items' => [
                                ['product_key' => 'MM-SOCIAL-CRECIMIENTO', 'quantity' => 1, 'price' => 1150, 'reason' => '3 redes y Reels'],
                                ['product_key' => 'MM-ADS-META', 'quantity' => 1, 'price' => 400, 'reason' => 'Pauta local Meta'],
                                ['product_key' => 'MM-ADS-SETUP', 'quantity' => 1, 'price' => 350, 'reason' => 'Setup inicial'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $result = app(AiProposalEngineService::class)->generateProposalFromNotes(
            $this->company,
            $this->user->id,
            [
                'client_name' => 'Restaurante La Bahía',
                'client_email' => 'hola@labahia.test',
                'meeting_notes' => 'Necesitamos redes sociales y anuncios locales en Meta.',
            ]
        );

        $this->assertEquals('omniroute', $result['analysis']['engine']);
        $this->assertEquals(Approval::STATUS_PENDING, $result['approval']->status);
        // Bundle rule bonified MM-ADS-SETUP ($350 -> $0): $1150 + $400 + $0 = $1550
        $this->assertEquals(1550.00, (float) $result['quote']->amount);

        Http::assertSent(function ($request) {
            return $request->url() === 'http://omniroute.local:20128/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer or_test_key_123')
                && ($request['model'] ?? null) === 'mikel-proposals-combo';
        });
    }
}
