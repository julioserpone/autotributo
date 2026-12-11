<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ActivateRetentionTable;
use App\Domain\Fiscal\Actions\CopyRetentionTable;
use App\Domain\Fiscal\Actions\CreateRetentionTable;
use App\Domain\Fiscal\Actions\DeleteRetentionTable;
use App\Domain\Fiscal\Actions\DiffRetentionTables;
use App\Domain\Fiscal\Actions\ReplaceRetentionTableRows;
use App\Domain\Fiscal\Actions\ValidateRetentionRows;
use App\Domain\Fiscal\Catalogs\RetentionRateExpressionParser;
use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionRateKind;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'retention-tables']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = retentionUser($this->tenant, MembershipRole::Owner);
    $this->assistant = retentionUser($this->tenant, MembershipRole::Assistant);
    $this->company = Company::factory()->create(['tenant_id' => $this->tenant->id]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * Construye un .xlsx que imita la publicación del SRI.
 */
function retentionSpreadsheet(): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Retenciones');

    $sheet->fromArray([
        ['PORCENTAJES DE RETENCIÓN EN LA FUENTE'],
        ['DESDE marzo 2026'],
        ['Código del Anexo', 'Detalle', 'Campo Formulario 103', 'Porcentajes vigentes'],
        ['303', ' Servicios profesionales', '311', '10'],
        ['304', 'Alquiler de bienes', '312', '2/mil'],
        ['305', 'Servicios a no residentes', '318', '3, 5, 8 (CDI con China)'],
        ['', 'Nota: tarifas sujetas a convenio.', '', ''],
        ['306', 'Transporte', '303', ''],
    ], null, 'A1', true);

    $path = tempnam(sys_get_temp_dir(), 'ret-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

/**
 * @param  list<RetentionTableRow>  $rows
 */
function retentionCreateTable(
    ?User $user,
    string $effectiveFrom = '2026-03-01',
    RetentionTableStatus $status = RetentionTableStatus::Draft,
    array $rows = [],
): RetentionRateTable {
    $rows = $rows === [] ? [
        new RetentionTableRow(code: '303', label: 'Servicios profesionales', form103Field: '311', rate: '10'),
        new RetentionTableRow(code: '305', label: 'Servicios a no residentes', form103Field: '318', rate: null, kind: RetentionRateKind::Conditional, rateExpression: '3, 5, 8', options: [
            ['rate' => '3', 'condition_key' => 'cdi', 'condition_label' => 'CDI con China'],
            ['rate' => '5', 'condition_key' => 'default', 'condition_label' => null],
        ]),
    ] : $rows;

    return app(CreateRetentionTable::class)->handle(
        taxType: RetentionTaxType::IncomeTax,
        effectiveFrom: CarbonImmutable::parse($effectiveFrom),
        name: 'Retenciones de prueba',
        rows: $rows,
        sourceFileName: 'marzo.xlsx',
        sourceChecksum: str_repeat('a', 64),
        user: $user,
        status: $status,
    );
}

it('lista, filtra y expone el detalle de una tabla de retenciones', function (): void {
    $table = retentionCreateTable($this->owner);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/retention-tables')
        ->assertOk()
        ->assertJsonPath('data.0.id', $table->id)
        ->assertJsonPath('data.0.tax_type', 'IR')
        ->assertJsonPath('data.0.tax_type_label', 'Impuesto a la Renta')
        ->assertJsonPath('data.0.rates.0.code', '303')
        ->assertJsonPath('data.0.rates.0.rate', '10.000000')
        ->assertJsonPath('data.0.rates.0.rate_kind_label', 'Tarifa única')
        ->assertJsonPath('data.0.rates.1.options.0.condition_label', 'CDI con China')
        ->assertJsonPath('meta.count', 1);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/retention-tables?tax_type=IVA')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/retention-tables?status=active')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/retention-tables/'.$table->id)
        ->assertOk()
        ->assertJsonPath('data.row_count', 2)
        ->assertJsonPath('data.status', 'draft');
});

it('previsualiza una publicación contrastándola con la tabla activa', function (): void {
    $previous = retentionCreateTable($this->owner, '2026-02-01', RetentionTableStatus::Active);

    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'marzo.xlsx',
                (string) file_get_contents(retentionSpreadsheet()),
            )->mimeType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'tax_type' => 'IR',
        ])
        ->assertOk()
        ->assertJsonPath('data.effective_from', '2026-03-01')
        ->assertJsonPath('data.sheet', 'Retenciones')
        ->assertJsonPath('data.row_count', 4)
        ->assertJsonPath('data.rows.0.code', '303')
        ->assertJsonPath('data.rows.1.kind', 'fixed')
        ->assertJsonPath('data.rows.1.rate', '0.2')
        ->assertJsonPath('data.rows.2.kind', 'conditional')
        ->assertJsonPath('data.notes', 'Nota: tarifas sujetas a convenio.')
        ->assertJsonPath('data.baseline_table_id', $previous->id);

    $diff = $response->json('data.diff');

    expect($diff['added'])->toBe(['304', '306'])
        ->and($diff['removed'])->toBe([])
        ->and($diff['unchanged'])->toBe(1)
        ->and($diff['changed'])->toHaveCount(1)
        ->and($diff['changed'][0]['code'])->toBe('305');
});

it('previsualiza usando una tabla de referencia explícita', function (): void {
    $baseline = retentionCreateTable($this->owner, '2025-12-01', RetentionTableStatus::Superseded);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'marzo.xlsx',
                (string) file_get_contents(retentionSpreadsheet()),
            ),
            'tax_type' => 'IR',
            'baseline_table_id' => $baseline->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.baseline_table_id', $baseline->id);
});

it('rechaza la previsualización sin fecha de vigencia determinable', function (): void {
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([
        ['SIN VIGENCIA'],
        ['Código del Anexo', 'Porcentajes vigentes'],
        ['303', '10'],
    ], null, 'A1', true);
    $path = tempnam(sys_get_temp_dir(), 'ret-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/preview', [
            'file' => UploadedFile::fake()->createWithContent('sin-vigencia.xlsx', (string) file_get_contents($path)),
            'tax_type' => 'IR',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'No se pudo determinar la fecha de vigencia. Indíquela manualmente.');
});

it('crea la tabla desde las filas confirmadas', function (): void {
    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables', [
            'tax_type' => 'IR',
            'effective_from' => '2026-03-01',
            'name' => 'Retenciones marzo 2026',
            'source_file_name' => 'marzo.xlsx',
            'source_checksum' => str_repeat('b', 64),
            'rows' => [
                ['code' => '303', 'label' => 'Servicios', 'form_103_field' => '311', 'rate' => '10'],
                [
                    'code' => '305',
                    'label' => 'No residentes',
                    'kind' => 'conditional',
                    'rate_expression' => '3, 5',
                    'options' => [
                        ['rate' => '3', 'condition_key' => 'cdi'],
                        ['rate' => '5', 'condition_key' => 'default'],
                    ],
                ],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Retenciones marzo 2026')
        ->assertJsonPath('data.row_count', 2)
        ->assertJsonPath('data.rates.1.rate_kind', 'conditional');

    expect($response->json('data.rates.1.options'))->toHaveCount(2);
});

it('devuelve 422 cuando las filas enviadas son inválidas', function (): void {
    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables', [
            'tax_type' => 'IR',
            'effective_from' => '2026-03-01',
            'name' => 'Inválida',
            'rows' => [
                ['code' => 'XX', 'label' => '', 'kind' => 'fixed', 'rate' => '150'],
                ['code' => 'XX', 'label' => 'Duplicada', 'kind' => 'none'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['rows.0.label', 'rows.0.rate']);
});

it('copia una tabla existente a un nuevo mes', function (): void {
    $source = retentionCreateTable($this->owner);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/copy', [
            'source_table_id' => $source->id,
            'effective_from' => '2026-04-01',
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Retenciones IR — Abril 2026')
        ->assertJsonPath('data.notes', 'Copiada de «Retenciones de prueba».')
        ->assertJsonPath('data.rates.0.code', '303')
        ->assertJsonPath('data.rates.0.rate', '10.000000');

    expect(RetentionRateTable::query()->count())->toBe(2);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/copy', [
            'source_table_id' => $source->id,
            'effective_from' => '2026-04-01',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Ya existe una tabla de retenciones para ese mes, año y tipo de impuesto.');
});

it('actualiza la fuente de una tabla conservando la vigencia', function (): void {
    $table = retentionCreateTable($this->owner);

    $this->actingAs($this->owner)
        ->putJson('/api/v1/retention-tables/'.$table->id.'/source', [
            'file' => UploadedFile::fake()->createWithContent(
                'marzo-revisado.xlsx',
                (string) file_get_contents(retentionSpreadsheet()),
            ),
        ])
        ->assertOk()
        ->assertJsonPath('data.row_count', 4)
        ->assertJsonPath('data.revision', 2)
        ->assertJsonPath('data.source_file_name', 'marzo-revisado.xlsx');

    $this->actingAs($this->owner)
        ->putJson('/api/v1/retention-tables/'.$table->id.'/source', [
            'file' => UploadedFile::fake()->createWithContent(
                'otra-fecha.xlsx',
                (string) file_get_contents(retentionSpreadsheet()),
            ),
            'effective_from' => '2026-05-01',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'La fecha de vigencia no puede cambiar al actualizar la fuente. Copie la tabla a un mes nuevo.');
});

it('activa una tabla y cierra la anterior', function (): void {
    $previous = retentionCreateTable($this->owner, '2026-02-01', RetentionTableStatus::Active);
    $table = retentionCreateTable($this->owner, '2026-03-01');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/'.$table->id.'/activate')
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.activated_by', $this->owner->id);

    $previous->refresh();

    expect($previous->status)->toBe(RetentionTableStatus::Superseded)
        ->and($previous->effective_to?->toDateString())->toBe('2026-02-28');
});

it('no permite activar dos veces la misma tabla', function (): void {
    $table = retentionCreateTable($this->owner, status: RetentionTableStatus::Active);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/retention-tables/'.$table->id.'/activate')
        ->assertStatus(422)
        ->assertJsonPath('message', 'Solo se puede activar una tabla en borrador.');
});

it('elimina una tabla activa y reabre la anterior', function (): void {
    $previous = retentionCreateTable($this->owner, '2026-02-01', RetentionTableStatus::Active);
    $table = retentionCreateTable($this->owner, '2026-03-01');

    app(ActivateRetentionTable::class)->handle($table, $this->owner);
    app(DeleteRetentionTable::class)->handle($table);

    $previous->refresh();

    expect(RetentionRateTable::query()->whereKey($table->id)->exists())->toBeFalse()
        ->and($previous->status)->toBe(RetentionTableStatus::Active)
        ->and($previous->effective_to)->toBeNull();
});

it('no elimina una tabla que toca un período cerrado', function (): void {
    $table = retentionCreateTable($this->owner);

    FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 3,
        'status' => 'closed',
        'locked_at' => now(),
    ]);

    $this->actingAs($this->owner)
        ->deleteJson('/api/v1/retention-tables/'.$table->id)
        ->assertStatus(422)
        ->assertJsonPath('message', 'No se puede eliminar una tabla cuya vigencia toca un período fiscal cerrado.');

    expect(RetentionRateTable::query()->whereKey($table->id)->exists())->toBeTrue();
});

it('destruye una tabla en borrador por API', function (): void {
    $table = retentionCreateTable($this->owner);

    $this->actingAs($this->owner)
        ->deleteJson('/api/v1/retention-tables/'.$table->id)
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(RetentionRateTable::query()->whereKey($table->id)->exists())->toBeFalse();
});

it('protege la escritura de tablas: el asistente no puede gestionarlas', function (): void {
    $table = retentionCreateTable($this->owner);

    $this->actingAs($this->assistant)
        ->getJson('/api/v1/retention-tables')
        ->assertOk();

    $this->actingAs($this->assistant)
        ->postJson('/api/v1/retention-tables/'.$table->id.'/activate')
        ->assertForbidden();

    $this->actingAs($this->assistant)
        ->deleteJson('/api/v1/retention-tables/'.$table->id)
        ->assertForbidden();
});

it('reemplaza las filas de una tabla activa y la devuelve a borrador', function (): void {
    $previous = retentionCreateTable($this->owner, '2026-02-01', RetentionTableStatus::Active);
    $table = retentionCreateTable($this->owner, '2026-03-01');

    app(ActivateRetentionTable::class)->handle($table, $this->owner);

    $updated = app(ReplaceRetentionTableRows::class)->handle(
        table: $table,
        rows: [new RetentionTableRow(code: '303', label: 'Servicios actualizados', rate: '12')],
        sourceFileName: 'rectificada.xlsx',
        user: $this->owner,
    );

    expect($updated->status)->toBe(RetentionTableStatus::Draft)
        ->and($updated->rates()->count())->toBe(1)
        ->and($updated->rates()->value('rate'))->toBe('12.000000')
        ->and($previous->fresh()->effective_to)->toBeNull();
});

it('rechaza reemplazos inválidos o sobre períodos cerrados', function (): void {
    $table = retentionCreateTable($this->owner);

    expect(fn (): RetentionRateTable => app(ReplaceRetentionTableRows::class)->handle(
        table: $table,
        rows: [new RetentionTableRow(code: 'XX', label: '', rate: null, kind: RetentionRateKind::Fixed)],
    ))->toThrow(InvalidArgumentException::class);

    FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 4,
        'status' => 'closed',
        'locked_at' => now(),
    ]);

    expect(fn (): RetentionRateTable => app(ReplaceRetentionTableRows::class)->handle(
        table: $table,
        rows: [new RetentionTableRow(code: '303', label: 'Servicios', rate: '10')],
    ))->toThrow(InvalidArgumentException::class, 'período fiscal cerrado');
});

it('calcula el diff entre una tabla base y filas candidatas', function (): void {
    $baseline = retentionCreateTable($this->owner, status: RetentionTableStatus::Active);

    $diff = app(DiffRetentionTables::class)->handle($baseline, [
        new RetentionTableRow(code: '303', label: 'Servicios profesionales', form103Field: '311', rate: '10'),
        new RetentionTableRow(code: '304', label: 'Alquiler', form103Field: '312', rate: '1'),
        new RetentionTableRow(code: '305', label: 'No residentes', form103Field: '318', rate: '37', rateExpression: '37 %'),
    ]);

    expect($diff['added'])->toBe(['304'])
        ->and($diff['removed'])->toBe([])
        ->and($diff['unchanged'])->toBe(1)
        ->and($diff['changed'])->toHaveCount(1)
        ->and($diff['changed'][0]['code'])->toBe('305')
        ->and($diff['changed'][0]['to']['rate'])->toBe('37');

    // La tabla base deja de tener un código que el candidato ya no trae.
    $removed = app(DiffRetentionTables::class)->handle($baseline, [
        new RetentionTableRow(code: '303', label: 'Servicios profesionales', form103Field: '311', rate: '10'),
    ]);

    expect($removed['removed'])->toBe(['305']);

    // La validación de dominio se prueba directamente sobre la acción.
    $issues = app(ValidateRetentionRows::class)->handle([
        new RetentionTableRow(code: 'XX', label: '', rate: '150'),
        new RetentionTableRow(code: 'XX', label: 'Duplicada', kind: RetentionRateKind::Conditional),
    ]);

    expect($issues)->toContain('Fila 1: código inválido «XX».')
        ->and($issues)->toContain('Fila 2: código «XX» duplicado.')
        ->and($issues)->toContain('Fila 2: tarifa condicional sin expresión.');

    expect(app(DiffRetentionTables::class)->handle(null, []))->toBe([
        'added' => [],
        'changed' => [],
        'removed' => [],
        'unchanged' => 0,
    ]);
});

it('interpreta la celda oficial de porcentajes del SRI', function (): void {
    $parser = app(RetentionRateExpressionParser::class);

    expect($parser->parse(null)['kind'])->toBe(RetentionRateKind::None)
        ->and($parser->parse(10)['rate'])->toBe('10')
        ->and($parser->parse('2,5')['rate'])->toBe('2.5')
        ->and($parser->parse('2/mil')['rate'])->toBe('0.2')
        ->and($parser->parse('25 o 37')['options'])->toHaveCount(2)
        ->and($parser->parse('3, 5, 8 (CDI con China)')['options'][0]['condition_key'])->toBe('cdi')
        ->and($parser->parse('0-37')['options'][0]['condition_key'])->toBe('range')
        ->and($parser->parse('solo caso especial')['options'][0]['condition_key'])->toBe('default');

    $row = $parser->toRow('303', 'Servicios', '10', '311', true, 'LRT');

    expect($row->rate)->toBe('10')
        ->and($row->changedInPublication)->toBeTrue()
        ->and($row->legalBasis)->toBe('LRT');
});

it('exige nombre único de vigencia y primer día del mes', function (): void {
    expect(fn (): RetentionRateTable => app(CreateRetentionTable::class)->handle(
        taxType: RetentionTaxType::IncomeTax,
        effectiveFrom: CarbonImmutable::parse('2026-03-02'),
        name: 'Día incorrecto',
        rows: [new RetentionTableRow(code: '303', label: 'Servicios', rate: '10')],
    ))->toThrow(InvalidArgumentException::class, 'día 1');

    retentionCreateTable($this->owner);

    expect(fn (): RetentionRateTable => retentionCreateTable($this->owner))
        ->toThrow(InvalidArgumentException::class, 'Ya existe una tabla');
});

it('resuelve el modelo por fecha y por scope activo', function (): void {
    $table = retentionCreateTable($this->owner, status: RetentionTableStatus::Active);

    expect(RetentionRateTable::query()->forDate('2026-03-15')->value('id'))->toBe($table->id)
        ->and(RetentionRateTable::query()->forDate('2026-02-15')->exists())->toBeFalse()
        ->and(RetentionRateTable::query()->active()->count())->toBe(1)
        ->and($table->coversDate('2026-03-01'))->toBeTrue()
        ->and($table->coversDate('2026-02-28'))->toBeFalse();

    $table->update(['effective_to' => '2026-03-31']);

    expect($table->fresh()->coversDate('2026-03-31'))->toBeTrue()
        ->and($table->fresh()->coversDate('2026-04-01'))->toBeFalse()
        ->and($table->fresh()->coversDate(Carbon::parse('2026-03-10')))->toBeTrue()
        ->and(RetentionRateTable::query()->forDate(Carbon::parse('2026-03-10'))->exists())->toBeTrue();
});

it('copia una tabla sin nombre usando el mes en español', function (): void {
    $source = retentionCreateTable($this->owner)->load(['rates.options']);

    $copy = app(CopyRetentionTable::class)->handle(
        source: $source,
        effectiveFrom: CarbonImmutable::parse('2026-12-01'),
    );

    expect($copy->name)->toContain('Diciembre 2026')
        ->and(Str::startsWith($copy->name, 'Retenciones IR'))->toBeTrue();
});

function retentionUser(Tenant $tenant, MembershipRole $role): User
{
    $user = User::factory()->create();

    $user->assignRole(Role::firstOrCreate([
        'name' => $role->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]));

    return $user;
}
