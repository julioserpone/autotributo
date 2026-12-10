<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Catalogs;

/**
 * Etapas fiscales que requieren validación del contador.
 *
 * La huella incluye el contenido mostrado para que cualquier cambio de alcance
 * vuelva a dejar la etapa pendiente sin borrar las decisiones anteriores.
 */
final class FiscalSignoffStageCatalog
{
    /**
     * @return list<array{key: string, version: int, title: string, summary: string, references: list<string>, source_files: list<array{id: string, label: string, language: string, description: string}>}>
     */
    public static function all(): array
    {
        /** @var list<array{key: string, version: int, title: string, summary: string, references: list<string>, source_files: list<array{id: string, label: string, language: string, description: string}>}> $stages */
        $stages = [
            [
                'key' => 'iva-and-retention-catalogs',
                'version' => 4,
                'title' => 'Catálogos de tarifas y retenciones',
                'summary' => 'Validar códigos, porcentajes y períodos de vigencia de IVA y retenciones frente a las tablas ATS y normativa aplicable. El 15 % (código 4) es continuo desde 2024-04-01 y se mantiene en 2026 por Circular SRI NAC-DGECCGC25-00006. El código 10 (13 %) se conserva solo como nota de control técnica de 2025, sin mandar en la liquidación. La tabla de retención de IVA se reingresó por naturaleza del pago (bienes 10 %, servicios 20 %, personas naturales 30 %, mano de obra 50 %, honorarios 70 %, liquidaciones de compra 100 %) con correspondencia 721-731.',
                'references' => ['app/Domain/Fiscal/Catalogs/FiscalCatalogData.php', 'Circular SRI NAC-DGECCGC25-00006', 'Ficha Técnica ATS, tablas de IVA y retenciones'],
            ],
            [
                'key' => 'expense-categories',
                'version' => 3,
                'title' => 'Categorías y deducibilidad',
                'summary' => 'Validar el árbol de categorías y las banderas de deducibilidad. Las subcategorías heredan la marca del padre como clasificación candidata, no como conclusión fiscal. Los activos fijos ya no se marcan como gasto deducible inmediato: se reconocen como propiedades, planta y equipo y su deducción llega por depreciación.',
                'references' => ['app/Domain/Classification/Catalogs/ExpenseCategoryData.php'],
            ],
            [
                'key' => 'form104-proportionality',
                'version' => 4,
                'title' => 'Proporcionalidad y crédito tributario',
                'summary' => 'Los contratos y la documentación del 104 cierran la fórmula del 563 como (411 + 412 + 415 + 416 + 417 + 418 + 420) / 419, con 6 decimales HALF_UP, y el 564 se aplica como (520 + 521 + 523 + 524 + 525 + 526 + 560) × 563, o (520 + … + 526) × 563 + 560 cuando el contador firma derecho pleno del 560 (full_credit_560). El factor no se estima en el borrador mientras no exista clasificación de naturaleza IVA de las ventas.',
                'references' => ['app/Domain/Fiscal/Services/Proportionality.php', 'Formulario e instructivo oficial 104 para período 2026', 'docs/02-implementation-plan.md §7.2'],
            ],
            [
                'key' => 'fiscal-risk-rules',
                'version' => 1,
                'title' => 'Reglas y severidades de hallazgos fiscales',
                'summary' => 'Validar los códigos, severidades y condiciones de resolución automática de hallazgos.',
                'references' => ['app/Domain/Fiscal/Enums/FiscalRiskCode.php', 'app/Domain/Fiscal/Services/FiscalRiskDetector.php'],
            ],
            [
                'key' => 'form104-official-lines',
                'version' => 4,
                'title' => 'Casilleros oficiales del Formulario 104',
                'summary' => 'El formulario oficial se alinea con el contrato del motor: las etiquetas de 409 y 419 incluyen el bloque 5 % (425/435) y confirman que 431/441 quedan informativos. El campo 420 se expone como dato manual, sin fila propia en el catálogo, porque es un componente del numerador del 563 y no un sumando del 419. Los campos 480–499 ya no se leen como 499 = 429.',
                'references' => ['app/Domain/Fiscal/Catalogs/Form104OfficialForm.php', 'Resolución NAC-DGERCGC16-00000210'],
            ],
            [
                'key' => 'period-aggregate-rate-resolution',
                'version' => 5,
                'title' => 'Resolución de tarifas en agregados',
                'summary' => 'La tarifa de cada línea se resuelve con el catálogo versionado vigente en la fecha de emisión del comprobante, no al fin del período. Un código fuera de su ventana o una tarifa del XML que contradiga al catálogo deja el agregado marcado para revisión en lugar de entrar sin respaldo. Reconcilia base y IVA por comprobante con drill-down.',
                'references' => ['app/Domain/Fiscal/Actions/ComputePeriodAggregates.php', 'Ficha Técnica del comprobante electrónico SRI'],
            ],
            [
                'key' => 'form104-complete-scope',
                'version' => 5,
                'title' => 'Alcance completo del Formulario 104',
                'summary' => 'Validar el mapeo de todos los casilleros y fórmulas oficiales, naturaleza IVA, notas de crédito/débito, arrastre y datos manuales. El total 409/419 incluye el bloque 5 % y excluye 431/441; el contrato de diferimiento marca 483/484/485/499 como estimación o pendiente y nunca como cero. Los casilleros sin fuente no se muestran como ceros.',
                'references' => ['docs/02-implementation-plan.md §7.2', 'Guía Formulario Impuesto al Valor Agregado IVA'],
            ],
            [
                'key' => 'ats-iva-nature-mapping',
                'version' => 3,
                'title' => 'Naturaleza IVA por código ATS',
                'summary' => 'La tabla codificada ATS define la tarifa (0, 5, 8, 12, 14, 15, no objeto 6, exento 7) por fecha. La naturaleza fiscal de la compra -derecho a crédito, activo fijo o uso mixto- no se deduce del código: requiere clasificación explícita por línea que alimente 500-564. Un código 6 o 7 no genera crédito; el 0 % solo lo justifica si la operación está amparada para el contribuyente.',
                'references' => ['Ficha Técnica ATS, tablas codificadas y sección de compras', 'app/Domain/Fiscal/Catalogs/FiscalCatalogData.php'],
            ],
            [
                'key' => 'ats-retention-mapping',
                'version' => 3,
                'title' => 'Retenciones IVA del Formulario 104',
                'summary' => 'La tabla de retención de IVA mapea la naturaleza del pago al casillero del formulario: transferencia de bienes muebles 10 % (721), prestación de servicios 20 % (723), servicios de personas naturales 30 % (725), servicios donde predomina la mano de obra 50 % (727), honorarios de personas naturales 70 % (729) y liquidaciones de compra/importaciones 100 % (731). Retenciones recibidas van en 609 y practicadas en 721-731/799; se concilia por comprobante.',
                'references' => ['Ficha Técnica ATS, tabla 11', 'app/Domain/Fiscal/Catalogs/FiscalCatalogData.php'],
            ],
        ];

        foreach ($stages as &$stage) {
            $stage['source_files'] = FiscalSignoffSourceCatalog::metadataForStage($stage['key']);
        }
        unset($stage);

        return $stages;
    }

    /**
     * @return array{key: string, version: int, title: string, summary: string, references: list<string>, source_files: list<array{id: string, label: string, language: string, description: string}>, fingerprint: string}|null
     */
    public static function find(string $key): ?array
    {
        foreach (self::all() as $stage) {
            if ($stage['key'] === $key) {
                return [...$stage, 'fingerprint' => self::fingerprint($stage)];
            }
        }

        return null;
    }

    /**
     * @param  array{key: string, version: int, title: string, summary: string, references: list<string>}  $stage
     */
    public static function fingerprint(array $stage): string
    {
        $fingerprintData = [
            'key' => $stage['key'],
            'version' => $stage['version'],
            'title' => $stage['title'],
            'summary' => $stage['summary'],
            'references' => $stage['references'],
        ];

        return hash('sha256', json_encode($fingerprintData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
