<?php

namespace Tests\Feature\MikelMedia;

use App\Factory\ClientContactFactory;
use App\Factory\ClientFactory;
use App\Factory\InvoiceFactory;
use App\Factory\InvoiceItemFactory;
use App\MikelMedia\Services\ClientOnboardingService;
use App\MikelMedia\Services\ServiceCatalogSeederService;
use App\MikelMedia\Services\TwentyCrmBridgeService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientLifecycleTest extends TestCase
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

        app(ServiceCatalogSeederService::class)->seedForCompany($this->company, $this->user->id);

        config()->set('mikel_media.twenty.api_url', 'http://twenty.test');
        config()->set('mikel_media.twenty.api_key', 'twenty_test_token');
        config()->set('mikel_media.taskview.api_url', 'http://taskview.test');
        config()->set('mikel_media.taskview.api_key', 'taskview_test_token');
        config()->set('mikel_media.review.hook_url', 'https://review.mikel.media/api/hooks/cliente');
        config()->set('mikel_media.review.hook_secret', 'review_hmac_secret_123');
        config()->set('mikel_media.telegram.enabled', false);
        config()->set('mikel_media.onboarding.enabled', true);
        config()->set('mikel_media.onboarding.auto_send_welcome', true);
        config()->set('mikel_media.onboarding.kickoff_url', 'https://cal.com/mikelmartinez/kickoff');
        config()->set('mikel_media.onboarding.exit_interview_url', 'https://cal.com/mikelmartinez/exit');
        config()->set('mikel_media.onboarding.google_review_url', 'https://g.page/r/mikelmedia/review');
    }

    public function test_calcom_webhooks_classify_discovery_kickoff_and_exit_and_sync_opportunity(): void
    {
        $createdOpp = false;
        Http::fake([
            'http://twenty.test/rest/people*' => function ($req) {
                if ($req->method() === 'POST') {
                    return Http::response(['data' => ['createPerson' => ['id' => 'per-1', 'companyId' => 'comp-1']]], 201);
                }
                return Http::response(['data' => ['people' => []]], 200);
            },
            'http://twenty.test/rest/companies*' => function ($req) {
                if ($req->method() === 'POST') {
                    return Http::response(['data' => ['createCompany' => ['id' => 'comp-1']]], 201);
                }
                return Http::response(['data' => ['companies' => []]], 200);
            },
            'http://twenty.test/rest/opportunities*' => function ($req) use (&$createdOpp) {
                if ($req->method() === 'POST') {
                    $createdOpp = true;
                    return Http::response(['data' => ['createOpportunity' => ['id' => 'opp-1']]], 201);
                }
                if ($req->method() === 'PATCH') {
                    return Http::response(['data' => ['updateOpportunity' => ['id' => 'opp-1']]], 200);
                }
                return Http::response([
                    'data' => [
                        'opportunities' => $createdOpp
                            ? [['id' => 'opp-1', 'stage' => 'MEETING', 'companyId' => 'comp-1']]
                            : [],
                    ],
                ], 200);
            },
            'http://twenty.test/rest/notes' => Http::response(['data' => ['createNote' => ['id' => 'note-1']]], 201),
            'http://twenty.test/rest/noteTargets' => Http::response(['data' => ['createNoteTarget' => ['id' => 'nt-1']]], 201),
        ]);

        $bridge = app(TwentyCrmBridgeService::class);

        // 1. Discovery call creates Opportunity in MEETING
        $discovery = $bridge->handleCalcomWebhook([
            'triggerEvent' => 'BOOKING_CREATED',
            'payload' => [
                'title' => 'Llamada de Descubrimiento',
                'startTime' => '2026-12-28T15:00:00Z',
                'attendees' => [
                    ['name' => 'Mikel', 'email' => 'mikel@mikel.media'],
                    ['name' => 'Ana Pérez', 'email' => 'ana@cafeisla.test'],
                ],
                'responses' => [
                    'company' => ['label' => 'Empresa', 'value' => 'Café Isla PR'],
                ],
            ],
        ]);

        $this->assertEquals('synced', $discovery['status']);
        $this->assertEquals('discovery', $discovery['meeting_kind']);
        $this->assertEquals('MEETING', $discovery['opportunity']['stage']);

        // 2. Kick-Off call classifies as kickoff and moves Opportunity to CUSTOMER with kickoff deadline
        $kickoff = $bridge->handleCalcomWebhook([
            'triggerEvent' => 'BOOKING_CREATED',
            'payload' => [
                'title' => 'Kick-Off Meeting — Café Isla PR',
                'startTime' => '2027-01-05T14:00:00Z',
                'attendees' => [
                    ['name' => 'Ana Pérez', 'email' => 'ana@cafeisla.test'],
                ],
            ],
        ]);

        $this->assertEquals('kickoff', $kickoff['meeting_kind']);
        $this->assertEquals('CUSTOMER', $kickoff['opportunity']['stage']);
        $this->assertEquals('exit', $bridge->classifyCalcomEvent('Exit Interview — Cierre de Proyecto'));
    }

    public function test_social_media_payment_updates_twentycrm_and_onboards_to_review_with_valid_hmac(): void
    {
        Mail::fake();

        Http::fake([
            'http://twenty.test/rest/companies*' => Http::response(['data' => ['companies' => [['id' => 'comp-social']]]], 200),
            'http://twenty.test/rest/people*' => Http::response(['data' => ['people' => [['id' => 'per-social', 'companyId' => 'comp-social']]]], 200),
            'http://twenty.test/rest/opportunities*' => Http::response(['data' => ['opportunities' => [['id' => 'opp-social', 'stage' => 'PROPOSAL']]]], 200),
            'http://twenty.test/rest/notes' => Http::response(['data' => ['createNote' => ['id' => 'note-pay-1']]], 201),
            'http://twenty.test/rest/noteTargets' => Http::response(['data' => ['id' => 'nt-1']], 201),
            'https://review.mikel.media/api/hooks/cliente' => Http::response(['ok' => true, 'clientId' => 'rev-cli-42', 'created' => true], 200),
        ]);

        [$invoice, $payment] = $this->makePaidInvoice('Clínica Caribe', 'sofia@caribe.test', [
            ['product_key' => 'MM-SOCIAL-CRECIMIENTO', 'notes' => 'Redes Sociales — Plan Crecimiento', 'cost' => 1150, 'quantity' => 1],
            ['product_key' => 'MM-ADS-META', 'notes' => 'Manejo de Anuncios — Meta Ads', 'cost' => 400, 'quantity' => 1],
        ], 1550.00, 1550.00);

        $service = app(ClientOnboardingService::class);
        $res = $service->handlePaymentCreated($payment);

        $this->assertEquals('review_content', $res['track']);
        $this->assertEquals('synced', $res['crm']['status']);
        $this->assertEquals('onboarded', $res['review']['status']);
        $this->assertEquals('not_applicable', $res['taskview']['status']);
        $this->assertEquals('sent', $res['welcome_email']['status']);

        // Verify Review webhook signature matches Review's verifySignature() format: t=<unix>,v1=<hmac_sha256>
        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://review.mikel.media/api/hooks/cliente') {
                return false;
            }
            $sigHeader = (string) $request->header('x-mm-signature')[0] ?? '';
            if (!preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $sigHeader, $m)) {
                return false;
            }
            $expected = hash_hmac('sha256', $m[1] . '.' . $request->body(), 'review_hmac_secret_123');
            $json = json_decode($request->body(), true);
            return hash_equals($expected, $m[2])
                && ($json['company'] ?? '') === 'Clínica Caribe'
                && ($json['monthly'] ?? 0) === 155000
                && ($json['contact']['email'] ?? '') === 'sofia@caribe.test';
        });

        // Verify TwentyCRM Company profile updated with verified enum values
        Http::assertSent(function ($request) {
            return $request->method() === 'PATCH'
                && $request->url() === 'http://twenty.test/rest/companies/comp-social'
                && ($request['tipoCliente'] ?? null) === 'NEGOCIO_LOCAL'
                && in_array('REDES', (array) ($request['servicios'] ?? []), true)
                && in_array('ANUNCIOS', (array) ($request['servicios'] ?? []), true);
        });

        // Idempotency check: re-running must not double-onboard to Review
        $second = $service->handlePaymentCreated($payment);
        $this->assertEquals('already_onboarded', $second['review']['status']);
        $this->assertEquals('skipped', $second['welcome_email']['status']);
    }

    public function test_project_payment_provisions_taskview_milestones_without_calling_review(): void
    {
        Mail::fake();

        $goalSeq = 100;
        Http::fake([
            'http://twenty.test/rest/*' => Http::response(['data' => ['id' => 'tw-1', 'companies' => [['id' => 'c-web']], 'people' => [['id' => 'p-web', 'companyId' => 'c-web']], 'opportunities' => []]], 200),
            'http://taskview.test/module/goals' => Http::response(['response' => ['id' => 701]], 200),
            'http://taskview.test/module/goal_lists' => function () use (&$goalSeq) {
                return Http::response(['response' => ['id' => ++$goalSeq]], 200);
            },
            'http://taskview.test/module/tasks' => function () use (&$goalSeq) {
                return Http::response(['response' => ['id' => ++$goalSeq]], 200);
            },
        ]);

        [$invoice, $payment] = $this->makePaidInvoice('DataZen PR', 'carlos@datazen.test', [
            ['product_key' => 'MM-WEB-PRO', 'notes' => 'Diseño Web — Plan Pro', 'cost' => 599, 'quantity' => 1],
            ['product_key' => 'MM-PM-SOLUCIONES-HR', 'notes' => 'Gerencia de Proyectos y Soluciones', 'cost' => 750, 'quantity' => 1],
        ], 1349.00, 674.50);

        $res = app(ClientOnboardingService::class)->handlePaymentCreated($payment);

        $this->assertEquals('project_milestones', $res['track']);
        $this->assertEquals('not_applicable', $res['review']['status']);
        $this->assertEquals('created', $res['taskview']['status']);
        $this->assertEquals('701', $res['taskview']['goal_id']);
        $this->assertCount(5, $res['taskview']['lists']);
        $this->assertEquals(11, $res['taskview']['tasks_count']);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'review.mikel.media'));
    }

    public function test_hybrid_client_routes_to_both_review_and_taskview_project_milestones(): void
    {
        Mail::fake();

        $idCounter = 200;
        Http::fake([
            'http://twenty.test/rest/*' => Http::response(['data' => ['id' => 'tw-h', 'companies' => [['id' => 'c-h']], 'people' => [['id' => 'p-h', 'companyId' => 'c-h']], 'opportunities' => []]], 200),
            'https://review.mikel.media/api/hooks/cliente' => Http::response(['ok' => true, 'clientId' => 'rev-h', 'created' => true], 200),
            'http://taskview.test/module/*' => function () use (&$idCounter) {
                return Http::response(['response' => ['id' => ++$idCounter]], 200);
            },
        ]);

        [$invoice, $payment] = $this->makePaidInvoice('Hotel Brisa', 'info@hotelbrisa.test', [
            ['product_key' => 'MM-SOCIAL-ESENCIAL', 'notes' => 'Redes Sociales', 'cost' => 650, 'quantity' => 1],
            ['product_key' => 'MM-WEB-LANDING', 'notes' => 'Landing Page', 'cost' => 750, 'quantity' => 1],
        ], 1400.00, 1025.00);

        $res = app(ClientOnboardingService::class)->handlePaymentCreated($payment);

        $this->assertEquals('hybrid', $res['track']);
        $this->assertEquals('onboarded', $res['review']['status']);
        $this->assertEquals('created', $res['taskview']['status']);
    }

    public function test_project_closeout_logs_case_study_and_creates_60_day_task_or_renewal_deal(): void
    {
        Mail::fake();

        Http::fake([
            'http://twenty.test/rest/companies*' => Http::response(['data' => ['companies' => [['id' => 'c-close']]]], 200),
            'http://twenty.test/rest/people*' => Http::response(['data' => ['people' => [['id' => 'p-close', 'companyId' => 'c-close']]]], 200),
            'http://twenty.test/rest/opportunities*' => function ($req) {
                if ($req->method() === 'POST') {
                    return Http::response(['data' => ['createOpportunity' => ['id' => 'opp-renew-2']]], 201);
                }
                return Http::response(['data' => ['opportunities' => [['id' => 'opp-old', 'stage' => 'CUSTOMER']]]], 200);
            },
            'http://twenty.test/rest/notes' => Http::response(['data' => ['createNote' => ['id' => 'note-cs-1']]], 201),
            'http://twenty.test/rest/noteTargets' => Http::response(['data' => ['id' => 'nt-cs']], 201),
            'http://twenty.test/rest/tasks' => Http::response(['data' => ['createTask' => ['id' => 'task-60d']]], 201),
            'http://twenty.test/rest/taskTargets' => Http::response(['data' => ['id' => 'tt-60d']], 201),
        ]);

        $service = app(ClientOnboardingService::class);

        // 1. Closed outcome -> Case Study note + 60-day check-in task + Exit Interview email
        $closed = $service->triggerProjectCloseout([
            'client_name' => 'DataZen PR',
            'contact_name' => 'Carlos Rivera',
            'contact_email' => 'carlos@datazen.test',
            'project_title' => 'Web Pro + Automatización Leads',
            'case_study_problem' => 'Perdían leads por falta de seguimiento.',
            'case_study_solution' => 'Sitio Web Pro conectado a TwentyCRM y Cal.com.',
            'case_study_results' => '+42% citas calificadas en 30 días.',
            'outcome' => 'closed',
            'send_client_email' => true,
        ]);

        $this->assertEquals('closed_out', $closed['status']);
        $this->assertEquals('note-cs-1', $closed['crm_note_id']);
        $this->assertEquals('task-60d', $closed['followup_task_id']);
        $this->assertTrue($closed['emailed_client']);

        // 2. Renewal outcome -> creates NEW Opportunity without overwriting old CUSTOMER deal
        $renew = $service->triggerProjectCloseout([
            'client_name' => 'DataZen PR',
            'contact_email' => 'carlos@datazen.test',
            'project_title' => 'Retainer Fase 2',
            'outcome' => 'renew',
            'renewal_amount' => 1150,
            'send_client_email' => false,
        ]);

        $this->assertEquals('opp-renew-2', $renew['renewal_opportunity_id']);
        $this->assertFalse($renew['emailed_client']);
    }

    private function makePaidInvoice(string $companyName, string $email, array $items, float $invoiceTotal, float $paidAmount): array
    {
        $client = ClientFactory::create($this->company->id, $this->user->id);
        $client->name = $companyName;
        $client->save();

        $contact = ClientContactFactory::create($this->company->id, $this->user->id);
        $contact->client_id = $client->id;
        $contact->first_name = explode(' ', $companyName)[0];
        $contact->last_name = 'Contacto';
        $contact->email = $email;
        $contact->is_primary = true;
        $contact->save();

        $lineItems = [];
        foreach ($items as $idx => $spec) {
            $li = InvoiceItemFactory::create();
            $li->product_key = $spec['product_key'];
            $li->notes = $spec['notes'];
            $li->cost = $spec['cost'];
            $li->quantity = $spec['quantity'];
            $li->line_total = $spec['cost'] * $spec['quantity'];
            $li->sort_id = $idx;
            $lineItems[] = $li;
        }

        $invoice = InvoiceFactory::create($this->company->id, $this->user->id);
        $invoice->client_id = $client->id;
        $invoice->number = 'MM-PS-TEST-' . Str::upper(Str::random(4));
        $invoice->amount = $invoiceTotal;
        $invoice->balance = max(0, $invoiceTotal - $paidAmount);
        $invoice->line_items = $lineItems;
        $invoice->save();

        $payment = new Payment();
        $payment->id = random_int(1000, 99999);
        $payment->company_id = $this->company->id;
        $payment->client_id = $client->id;
        $payment->amount = $paidAmount;
        $payment->date = '2026-12-26';
        $payment->transaction_reference = 'pi_test_' . Str::random(8);
        $payment->setRelation('client', $client->fresh('contacts'));
        $payment->setRelation('invoices', collect([$invoice]));

        return [$invoice, $payment];
    }
}
