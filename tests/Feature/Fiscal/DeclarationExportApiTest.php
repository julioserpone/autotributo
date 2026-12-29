<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Reporting\Jobs\GenerateDeclarationExportJob;
use App\Domain\Reporting\Models\Export;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Smalot\PdfParser\Parser as PdfParser;
use Spatie\Permission\Models\Role;
use Tests\Support\DeclarationExportFixtures;

uses(RefreshDatabase::class);

function exportUser(Tenant $tenant, MembershipRole $role): User
{
    $user = User::factory()->create();

    $user->assignRole(Role::firstOrCreate([
        'name' => $role->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]));

    return $user;
}

function exportUrl(Company $company, TaxDeclaration $declaration, ?Export $export = null): string
{
    $base = '/api/v1/companies/'.$company->public_id.'/declarations/'.$declaration->id.'/exports';

    return $export instanceof Export ? $base.'/'.$export->public_id : $base;
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-29 10:00:00'));

    $this->tenant = Tenant::factory()->create([
        'slug' => 'export-tenant',
        'name' => 'Estudio Contable Exportación',
        'settings' => [
            'branding' => [
                'studio_name' => 'Estudio Contable Exportación',
                'primary_color' => '#1d4ed8',
                'responsible_name' => 'María Contadora',
                'responsible_title' => 'Contadora pública autorizada',
            ],
        ],
    ]);

    app(TenantContext::class)->initialize($this->tenant);
    Storage::fake('exports');

    $this->owner = exportUser($this->tenant, MembershipRole::Owner);
    $this->accountant = exportUser($this->tenant, MembershipRole::Accountant);
    $this->assistant = exportUser($this->tenant, MembershipRole::Assistant);
    $this->viewer = exportUser($this->tenant, MembershipRole::Viewer);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => DeclarationExportFixtures::RUC,
        'legal_name' => DeclarationExportFixtures::LEGAL_NAME,
    ]);

    $this->declaration = DeclarationExportFixtures::declaration($this->company, $this->owner);

    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '01',
        'issue_date' => '2026-09-15',
        'direction' => FiscalDocument::DIRECTION_RECEIVED,
        'issuer_ruc' => '1758871873001',
        'issuer_name' => 'PROVEEDOR SINTÉTICO S.A.',
        'receiver_ruc' => DeclarationExportFixtures::RUC,
        'receiver_name' => DeclarationExportFixtures::LEGAL_NAME,
        'subtotal_cents' => 200_000,
        'tax_cents' => 30_000,
        'total_cents' => 230_000,
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
    Carbon::setTestNow();
});

it('encola la exportación PDF en la cola reports y audita la solicitud', function (): void {
    Queue::fake();

    $response = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf']);

    $response->assertStatus(202)
        ->assertJsonPath('data.type', Export::TYPE_DECLARATION_PDF)
        ->assertJsonPath('data.format', 'pdf')
        ->assertJsonPath('data.status', Export::STATUS_QUEUED)
        ->assertJsonPath('data.download_url', null);

    $export = Export::query()->firstOrFail();

    expect($export->status)->toBe(Export::STATUS_QUEUED)
        ->and($export->public_id)->toHaveLength(26);

    Queue::assertPushedOn('reports', GenerateDeclarationExportJob::class, function (GenerateDeclarationExportJob $job) use ($export): bool {
        return $job->exportId === $export->id;
    });

    $this->assertDatabaseHas('audit_logs', [
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'event' => 'export',
        'auditable_type' => TaxDeclaration::class,
        'auditable_id' => $this->declaration->id,
    ]);
});

it('reutiliza una exportación en cola para el mismo formato', function (): void {
    Queue::fake();

    $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    expect(Export::query()->count())->toBe(1);
    Queue::assertPushed(GenerateDeclarationExportJob::class, 1);
});

it('protege la exportación por rol: viewer y assistant no exportan', function (User $user): void {
    $this->actingAs($user)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(403);

    expect(Export::query()->count())->toBe(0);
})->with([
    'viewer' => fn () => test()->viewer,
    'assistant' => fn () => test()->assistant,
]);

it('permite exportar a owner y accountant', function (): void {
    Queue::fake();

    $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'xlsx'])
        ->assertStatus(202);

    $this->actingAs($this->accountant)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'xlsx'])
        ->assertStatus(202);
});

it('valida el formato de exportación', function (): void {
    $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'csv'])
        ->assertStatus(422)
        ->assertJsonPath('errors.format.0', 'validation.in');
});

it('genera el PDF en la cola, expone URL firmada y sirve el archivo', function (): void {
    Queue::fake();

    $created = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $exportId = $created->json('data.id');
    $export = Export::query()->where('public_id', $exportId)->firstOrFail();

    (new GenerateDeclarationExportJob($export->id))->handle();

    $export->refresh();

    expect($export->status)->toBe(Export::STATUS_COMPLETED)
        ->and($export->filename)->toBe('104-1790016919001-2026-09-v1.pdf')
        ->and($export->mime_type)->toBe('application/pdf')
        ->and($export->size)->toBeGreaterThan(1000)
        ->and($export->checksum)->toHaveLength(64)
        ->and($export->expires_at)->not->toBeNull();

    $declaration = $this->declaration->refresh();

    expect($declaration->pdf_path)->toBe($export->path);
    expect(Storage::disk('exports')->exists($export->path))->toBeTrue();

    $status = $this->actingAs($this->owner)
        ->getJson(exportUrl($this->company, $this->declaration, $export))
        ->assertOk()
        ->assertJsonPath('data.status', Export::STATUS_COMPLETED)
        ->assertJsonPath('data.filename', '104-1790016919001-2026-09-v1.pdf');

    $downloadUrl = (string) $status->json('data.download_url');

    expect($downloadUrl)->toContain('/api/v1/exports/'.$export->public_id.'/download')
        ->and($downloadUrl)->toContain('signature=');

    $download = $this->actingAs($this->owner)->get($downloadUrl);

    $download->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('104-1790016919001-2026-09-v1.pdf');

    $binary = $download->streamedContent();

    expect($binary)->toStartWith('%PDF-');

    $text = (new PdfParser)->parseContent($binary)->getText();

    expect($text)
        ->toContain('Estudio Contable Exportación')
        ->toContain('ACME EXPORTACIONES S.A.')
        ->toContain('1790016919001')
        ->toContain('Septiembre 2026')
        ->toContain('401')
        ->toContain('5,000.00')
        ->toContain('750.00')
        ->toContain('300.00')
        ->toContain('Confirmado por el contador')
        ->toContain('María Contadora')
        ->toContain('Contadora pública autorizada')
        ->toContain('NAC-DGERCGC16-00000210');
});

it('coincide con el snapshot de texto del PDF', function (): void {
    Queue::fake();

    $created = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $export = Export::query()->where('public_id', $created->json('data.id'))->firstOrFail();

    (new GenerateDeclarationExportJob($export->id))->handle();
    $export->refresh();

    $binary = Storage::disk('exports')->get($export->path);
    $text = (new PdfParser)->parseContent((string) $binary)->getText();

    $expected = (string) file_get_contents(base_path('tests/Fixtures/golden/104/export-pdf-snapshot.txt'));

    expect(rtrim($text))->toBe(rtrim($expected));
});

it('genera el Excel con hojas de resumen, detalle y comprobantes', function (): void {
    Queue::fake();

    $created = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'xlsx'])
        ->assertStatus(202);

    $export = Export::query()->where('public_id', $created->json('data.id'))->firstOrFail();

    (new GenerateDeclarationExportJob($export->id))->handle();
    $export->refresh();

    expect($export->status)->toBe(Export::STATUS_COMPLETED)
        ->and($export->filename)->toBe('104-1790016919001-2026-09-v1.xlsx')
        ->and($export->mime_type)->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $path = Storage::disk('exports')->path($export->path);
    $spreadsheet = IOFactory::load($path);

    expect($spreadsheet->getSheetNames())->toBe(['Resumen', 'Detalle', 'Comprobantes']);

    $summary = $spreadsheet->getSheetByName('Resumen');
    $detail = $spreadsheet->getSheetByName('Detalle');
    $documents = $spreadsheet->getSheetByName('Comprobantes');

    expect($summary)->not->toBeNull()
        ->and($detail)->not->toBeNull()
        ->and($documents)->not->toBeNull();

    expect((string) $summary->getCell('A1')->getValue())->toContain('Formulario 104')
        ->and((string) $summary->getCell('A2')->getValue())->toBe('Estudio')
        ->and((string) $summary->getCell('B2')->getValue())->toBe('Estudio Contable Exportación')
        ->and((string) $summary->getCell('B4')->getValue())->toBe('1790016919001')
        ->and((string) $summary->getCell('A6')->getValue())->toBe('Período')
        ->and((string) $summary->getCell('B6')->getValue())->toBe('Septiembre 2026')
        ->and((string) $summary->getCell('B10')->getValue())->toBe('Aprobada')
        ->and((string) $summary->getCell('B12')->getValue())->toBe('María Contadora');

    expect((string) $detail->getCell('A1')->getValue())->toBe('Casillero')
        ->and((string) $detail->getCell('A2')->getValue())->toBe('401')
        ->and((string) $detail->getCell('C2')->getValue())->toBe('Ventas locales tarifa 15 %')
        ->and((float) $detail->getCell('D2')->getValue())->toBe(5000.0)
        ->and((string) $detail->getCell('A7')->getValue())->toBe('564')
        ->and((string) $detail->getCell('F7')->getValue())->toBe('Confirmado');

    expect((string) $documents->getCell('A1')->getValue())->toBe('Tipo')
        ->and((string) $documents->getCell('A2')->getValue())->toBe('01')
        ->and((string) $documents->getCell('F2')->getValue())->toBe('PROVEEDOR SINTÉTICO S.A.')
        ->and((float) $documents->getCell('K2')->getValue())->toBe(2300.0);
});

it('rechaza una URL firmada expirada y devuelve 410 si el artefacto expiró', function (): void {
    Queue::fake();

    $created = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $export = Export::query()->where('public_id', $created->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($export->id))->handle();
    $export->refresh();

    $downloadUrl = $this->actingAs($this->owner)
        ->getJson(exportUrl($this->company, $this->declaration, $export))
        ->assertOk()
        ->json('data.download_url');

    $this->travel(31)->minutes();

    $this->actingAs($this->owner)
        ->get((string) $downloadUrl)
        ->assertStatus(403);

    $this->actingAs($this->owner)
        ->getJson(exportUrl($this->company, $this->declaration, $export))
        ->assertOk()
        ->assertJsonPath('data.expired', true)
        ->assertJsonPath('data.download_url', null);
});

it('marca la exportación como fallida cuando el tipo no está soportado', function (): void {
    $export = Export::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'tax_declaration_id' => $this->declaration->id,
        'user_id' => $this->owner->id,
        'type' => 'ats_csv',
        'status' => Export::STATUS_QUEUED,
        'disk' => 'exports',
    ]);

    (new GenerateDeclarationExportJob($export->id))->handle();

    $export->refresh();

    expect($export->status)->toBe(Export::STATUS_FAILED)
        ->and($export->error)->toContain('no soportado');
});

it('niega estado y descarga a un rol sin permiso de exportación', function (): void {
    Queue::fake();

    $created = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $export = Export::query()->where('public_id', $created->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($export->id))->handle();
    $export->refresh();

    $this->actingAs($this->viewer)
        ->getJson(exportUrl($this->company, $this->declaration, $export))
        ->assertStatus(403);

    $downloadUrl = $this->actingAs($this->owner)
        ->getJson(exportUrl($this->company, $this->declaration, $export))
        ->json('data.download_url');

    $this->actingAs($this->viewer)
        ->get((string) $downloadUrl)
        ->assertStatus(403);

    $this->actingAs($this->assistant)
        ->get((string) $downloadUrl)
        ->assertStatus(403);
});

it('no permite ver ni descargar exportaciones de otro tenant', function (): void {
    Queue::fake();

    $otherTenant = Tenant::factory()->create(['slug' => 'other-export-tenant']);
    $otherUser = exportUser($otherTenant, MembershipRole::Owner);

    $foreign = app(TenantContext::class)->run($otherTenant, function () use ($otherTenant, $otherUser): array {
        $company = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '0990000018001',
            'legal_name' => 'OTRO CONTRIBUYENTE S.A.',
        ]);

        $declaration = DeclarationExportFixtures::declaration($company, $otherUser, null, [
            'tenant_id' => $otherTenant->id,
        ]);

        $export = Export::query()->create([
            'tenant_id' => $otherTenant->id,
            'company_id' => $company->id,
            'tax_declaration_id' => $declaration->id,
            'user_id' => $otherUser->id,
            'type' => Export::TYPE_DECLARATION_PDF,
            'status' => Export::STATUS_COMPLETED,
            'disk' => 'exports',
            'path' => 'declarations/104/2026/09/104-0990000018001-2026-09-v1.pdf',
            'filename' => '104-0990000018001-2026-09-v1.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'expires_at' => now()->addMinutes(30),
        ]);

        return [$company, $declaration, $export];
    });

    [$foreignCompany, $foreignDeclaration, $foreignExport] = $foreign;

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$foreignCompany->public_id.'/declarations/'.$foreignDeclaration->id.'/exports/'.$foreignExport->public_id)
        ->assertStatus(404);

    $this->actingAs($this->owner)
        ->getJson(exportUrl($this->company, $this->declaration, $foreignExport))
        ->assertStatus(404);

    $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $foreignDeclaration), ['format' => 'pdf'])
        ->assertStatus(404);

    $signedForeignUrl = URL::temporarySignedRoute(
        'api.v1.exports.download',
        now()->addMinutes(10),
        ['export' => $foreignExport->public_id],
    );

    $this->actingAs($this->owner)
        ->get($signedForeignUrl)
        ->assertStatus(404);
});

it('impide modificar el contenido de una declaración aprobada al guardar la ruta de exportación', function (): void {
    Queue::fake();

    $created = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $this->declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $export = Export::query()->where('public_id', $created->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($export->id))->handle();
    $export->refresh();

    expect($this->declaration->refresh()->pdf_path)->toBe($export->path)
        ->and($this->declaration->status->value)->toBe('approved');
});

it('exporta el Formulario 103 en PDF y Excel con sus retenciones', function (): void {
    Queue::fake();

    $payload = [
        'company' => [
            'public_id' => $this->company->public_id,
            'legal_name' => DeclarationExportFixtures::LEGAL_NAME,
            'ruc' => DeclarationExportFixtures::RUC,
        ],
        'period' => [
            'form_code' => '103',
            'year' => 2026,
            'month' => 9,
            'from' => '2026-09-01',
            'to' => '2026-09-30',
            'has_period' => true,
            'aggregation_status' => 'completed',
            'aggregation_error' => null,
            'unclassified_retention_lines' => 0,
        ],
        'status' => [
            'draft' => false,
            'editable' => false,
            'source' => 'declaration',
            'requires_signoff' => false,
            'notice' => '',
        ],
        'lines' => [
            ['tax_type' => 'renta', 'retention_code' => '312', 'base_cents' => 800_000, 'retained_cents' => 8_000, 'documents_count' => 2],
            ['tax_type' => 'IVA', 'retention_code' => '723', 'base_cents' => 50_000, 'retained_cents' => 10_000, 'documents_count' => 1],
        ],
    ];

    $declaration = DeclarationExportFixtures::declaration($this->company, $this->owner, $payload, [
        'form_code' => '103',
        'period_kind' => PeriodKind::Monthly,
    ]);

    $pdfResponse = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $pdfExport = Export::query()->where('public_id', $pdfResponse->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($pdfExport->id))->handle();
    $pdfExport->refresh();

    expect($pdfExport->status)->toBe(Export::STATUS_COMPLETED)
        ->and($pdfExport->filename)->toBe('103-1790016919001-2026-09-v1.pdf');

    $text = (new PdfParser)->parseContent(
        (string) Storage::disk('exports')->get($pdfExport->path),
    )->getText();

    expect($text)
        ->toContain('Retenciones practicadas')
        ->toContain('312')
        ->toContain('8,000.00')
        ->toContain('100.00')
        ->toContain('Total retenido');

    $xlsxResponse = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $declaration), ['format' => 'xlsx'])
        ->assertStatus(202);

    $xlsxExport = Export::query()->where('public_id', $xlsxResponse->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($xlsxExport->id))->handle();
    $xlsxExport->refresh();

    expect($xlsxExport->status)->toBe(Export::STATUS_COMPLETED)
        ->and($xlsxExport->filename)->toBe('103-1790016919001-2026-09-v1.xlsx');

    $spreadsheet = IOFactory::load(Storage::disk('exports')->path($xlsxExport->path));
    $detail = $spreadsheet->getSheetByName('Detalle');

    expect($spreadsheet->getSheetNames())->toBe(['Resumen', 'Detalle', 'Comprobantes'])
        ->and($detail)->not->toBeNull()
        ->and((string) $detail->getCell('A2')->getValue())->toBe('renta')
        ->and((string) $detail->getCell('B2')->getValue())->toBe('312')
        ->and((float) $detail->getCell('C2')->getValue())->toBe(8000.0)
        ->and((float) $detail->getCell('E2')->getValue())->toBe(80.0)
        ->and((int) $detail->getCell('G2')->getValue())->toBe(2);
});

it('exporta el Formulario 102 en PDF y Excel con sus topes', function (): void {
    Queue::fake();

    $payload = [
        'company' => [
            'public_id' => $this->company->public_id,
            'legal_name' => DeclarationExportFixtures::LEGAL_NAME,
            'ruc' => DeclarationExportFixtures::RUC,
        ],
        'period' => [
            'form_code' => '102',
            'year' => 2026,
            'month' => 12,
            'dependents' => 0,
        ],
        'status' => [
            'draft' => false,
            'editable' => false,
            'source' => 'declaration',
            'requires_signoff' => false,
            'notice' => '',
        ],
        'lines' => [
            ['category_code' => 'EDU', 'category_name' => 'Educación', 'total_cents' => 4_000_000, 'documents_count' => 8],
            ['category_code' => 'HEALTH', 'category_name' => 'Salud', 'total_cents' => 3_000_000, 'documents_count' => 5],
        ],
        'caps' => [
            'global_cap_cents' => 575_260,
            'global_total_cents' => 7_000_000,
            'excess_cents' => 6_424_740,
            'catastrophic_cap_cents' => 8_218_000,
            'baskets' => 7,
        ],
    ];

    $declaration = DeclarationExportFixtures::declaration($this->company, $this->owner, $payload, [
        'form_code' => '102',
        'month' => 12,
        'period_kind' => PeriodKind::Annual,
    ]);

    $pdfResponse = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $declaration), ['format' => 'pdf'])
        ->assertStatus(202);

    $pdfExport = Export::query()->where('public_id', $pdfResponse->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($pdfExport->id))->handle();
    $pdfExport->refresh();

    expect($pdfExport->status)->toBe(Export::STATUS_COMPLETED)
        ->and($pdfExport->filename)->toBe('102-1790016919001-2026-12-v1.pdf');

    $text = (new PdfParser)->parseContent(
        (string) Storage::disk('exports')->get($pdfExport->path),
    )->getText();

    expect($text)
        ->toContain('Gastos personales')
        ->toContain('Educación')
        ->toContain('40,000.00')
        ->toContain('Resumen de topes')
        ->toContain('Tope global de gastos personales')
        ->toContain('5,752.60')
        ->toContain('64,247.40');

    $xlsxResponse = $this->actingAs($this->owner)
        ->postJson(exportUrl($this->company, $declaration), ['format' => 'xlsx'])
        ->assertStatus(202);

    $xlsxExport = Export::query()->where('public_id', $xlsxResponse->json('data.id'))->firstOrFail();
    (new GenerateDeclarationExportJob($xlsxExport->id))->handle();
    $xlsxExport->refresh();

    expect($xlsxExport->status)->toBe(Export::STATUS_COMPLETED)
        ->and($xlsxExport->filename)->toBe('102-1790016919001-2026-12-v1.xlsx');

    $spreadsheet = IOFactory::load(Storage::disk('exports')->path($xlsxExport->path));
    $detail = $spreadsheet->getSheetByName('Detalle');

    expect($spreadsheet->getSheetNames())->toBe(['Resumen', 'Detalle', 'Comprobantes'])
        ->and($detail)->not->toBeNull()
        ->and((string) $detail->getCell('A2')->getValue())->toBe('EDU')
        ->and((string) $detail->getCell('B2')->getValue())->toBe('Educación')
        ->and((float) $detail->getCell('C2')->getValue())->toBe(40000.0)
        ->and((int) $detail->getCell('E2')->getValue())->toBe(8);
});
