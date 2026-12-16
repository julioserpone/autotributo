<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Catalogs;

/**
 * Estructura del formulario oficial del 104 (Resolución NAC-DGERCGC16-00000210).
 *
 * Los casilleros del SRI se identifican por un **campo** numérico (columna
 * `campo` del XLS) y el sistema los identifica por `line_code`. Para el
 * formulario 104 ambos coinciden, pero se mantiene la columna explícita para
 * no depender de esa coincidencia al generar el archivo de importación.
 *
 * El formulario se agrupa como el **asistente del SRI** (F5-09b): cinco
 * acordeones visibles (`ventas`, `compras`, `resumen`, `retenciones`, `pago`)
 * y dos condicionales por perfil (`tarifa_variable` y `devolucion_isd`).
 * Dentro de cada grupo, los bloques declaran sus columnas numéricas
 * (`bruto`, `neto`, `impuesto` o `value`) y cada campo declara fila, columna y
 * `span`, para reproducir la grilla real y sus celdas fusionadas.
 *
 * `section` conserva la agrupación histórica del cálculo (ventas, liquidación,
 * compras, resumen, retención y pago) para no romper el contrato anterior de
 * la API ni las declaraciones ya guardadas.
 *
 * `visibility` no oculta la cifra: el campo sigue viajando en el borrador con
 * `visible = false` para que «Ver formulario completo» lo muestre. La
 * visibilidad depende del cuestionario del paso 2.
 */
final class Form104OfficialForm
{
    public const FORM_CODE = '104';

    public const RESOLUTION = 'NAC-DGERCGC16-00000210';

    /**
     * Columnas de la grilla oficial de ventas y compras.
     *
     * @var list<array{key: string, label: string, subtitle: string|null}>
     */
    private const MONEY_COLUMNS = [
        ['key' => 'bruto', 'label' => 'VALOR BRUTO', 'subtitle' => null],
        ['key' => 'neto', 'label' => 'VALOR NETO', 'subtitle' => '(VALOR BRUTO - N/C)'],
        ['key' => 'impuesto', 'label' => 'IMPUESTO GENERADO', 'subtitle' => null],
    ];

    /**
     * Columna única de los bloques de liquidación, resumen y retenciones.
     *
     * @var list<array{key: string, label: string, subtitle: string|null}>
     */
    private const SINGLE_COLUMN = [
        ['key' => 'value', 'label' => '', 'subtitle' => null],
    ];

    /**
     * Títulos de las secciones históricas del cálculo.
     *
     * @var array<string, string>
     */
    private const SECTION_TITLES = [
        'ventas' => 'Resumen de ventas y otras operaciones del período',
        'liquidacion' => 'Liquidación del IVA en el mes',
        'compras' => 'Resumen de adquisiciones y pagos',
        'resumen' => 'Resumen impositivo (agente de percepción del IVA)',
        'retencion' => 'Agente de retención del IVA',
        'pago' => 'Total consolidado y pago',
    ];

    /**
     * Grupos (acordeones) del formulario, en el orden del portal del SRI.
     *
     * @return list<array{
     *     key: string,
     *     title: string,
     *     visibility: string|null,
     *     blocks: list<array{
     *         key: string,
     *         title: string,
     *         columns: list<string>,
     *         fields: list<array<string, mixed>>
     *     }>
     * }>
     */
    public static function groups(): array
    {
        return [
            [
                'key' => 'tarifa_variable',
                'title' => 'Tarifa variable de IVA para actividades turísticas',
                'visibility' => 'tourism',
                'blocks' => [
                    [
                        'key' => 'tarifa_variable',
                        'title' => 'Tarifa variable de IVA para actividades turísticas',
                        'columns' => ['bruto', 'neto'],
                        'fields' => [
                            self::field('203', 'Tarifa reducida seleccionada (turismo / tarifa variable)', 'ventas', column: 'value', span: 2, row: 1, dataType: 'rate', visibility: 'tourism'),
                            self::field('410', 'Ventas locales gravadas tarifa variable (temporal o reducida por decreto)', 'ventas', column: 'bruto', span: 1, row: 2, visibility: 'tourism'),
                            self::field('430', 'Ventas locales netas gravadas tarifa variable', 'ventas', column: 'neto', span: 1, row: 2, visibility: 'tourism'),
                            self::field('420', 'Ventas netas con tarifa variable que dan derecho a crédito (numerador del factor 563)', 'ventas', column: 'neto', span: 1, row: 3, visibility: 'tourism', manual: true),
                        ],
                    ],
                ],
            ],
            [
                'key' => 'ventas',
                'title' => 'Ventas',
                'visibility' => null,
                'blocks' => [
                    [
                        'key' => 'resumen',
                        'title' => 'Resumen de ventas y otras operaciones del período que declara',
                        'columns' => ['bruto', 'neto', 'impuesto'],
                        'fields' => [
                            self::field('401', 'Ventas locales (excluye activos fijos) gravadas tarifa diferente de cero', 'ventas', column: 'bruto', row: 1),
                            self::field('411', 'Ventas locales netas gravadas tarifa diferente de cero', 'ventas', column: 'neto', row: 1),
                            self::field('421', 'IVA generado en ventas locales gravadas tarifa diferente de cero', 'ventas', column: 'impuesto', row: 1),
                            self::field('402', 'Ventas de activos fijos gravadas tarifa diferente de cero', 'ventas', column: 'bruto', row: 2, visibility: 'foreign_trade'),
                            self::field('412', 'Ventas netas de activos fijos gravadas tarifa diferente de cero', 'ventas', column: 'neto', row: 2, visibility: 'foreign_trade'),
                            self::field('422', 'IVA generado en ventas de activos fijos gravadas tarifa diferente de cero', 'ventas', column: 'impuesto', row: 2, visibility: 'foreign_trade'),
                            self::field('425', 'Ventas locales (excluye activos fijos) gravadas tarifa 5%', 'ventas', column: 'bruto', row: 3, visibility: 'construction'),
                            self::field('435', 'Ventas locales (excluye activos fijos) gravadas tarifa 5%', 'ventas', column: 'neto', row: 3, visibility: 'construction'),
                            self::field('445', 'Ventas locales (excluye activos fijos) gravadas tarifa 5%', 'ventas', column: 'impuesto', row: 3, visibility: 'construction'),
                            self::field('423', 'IVA generado en la diferencia entre ventas y notas de crédito con distinta tarifa (ajuste a pagar)', 'ventas', column: 'impuesto', row: 4),
                            self::field('424', 'IVA generado en la diferencia entre ventas y notas de crédito con distinta tarifa (ajuste a favor)', 'ventas', column: 'impuesto', row: 5, visibility: 'credit_notes'),
                            self::field('403', 'Ventas locales gravadas tarifa 0 % que no dan derecho a crédito tributario', 'ventas', column: 'bruto', row: 6),
                            self::field('413', 'Ventas locales netas gravadas tarifa 0 % que no dan derecho a crédito tributario', 'ventas', column: 'neto', row: 6),
                            self::field('404', 'Ventas de activos fijos gravadas tarifa 0 % que no dan derecho a crédito tributario', 'ventas', column: 'bruto', row: 7),
                            self::field('414', 'Ventas netas de activos fijos gravadas tarifa 0 % que no dan derecho a crédito tributario', 'ventas', column: 'neto', row: 7),
                            self::field('405', 'Ventas locales gravadas tarifa 0 % que dan derecho a crédito tributario', 'ventas', column: 'bruto', row: 8),
                            self::field('415', 'Ventas locales netas gravadas tarifa 0 % que dan derecho a crédito tributario', 'ventas', column: 'neto', row: 8),
                            self::field('406', 'Ventas de activos fijos gravadas tarifa 0 % que dan derecho a crédito tributario', 'ventas', column: 'bruto', row: 9),
                            self::field('416', 'Ventas netas de activos fijos gravadas tarifa 0 % que dan derecho a crédito tributario', 'ventas', column: 'neto', row: 9),
                            self::field('407', 'Exportaciones de bienes', 'ventas', column: 'bruto', row: 10, visibility: 'exports'),
                            self::field('417', 'Exportaciones de bienes (valor neto)', 'ventas', column: 'neto', row: 10, visibility: 'exports'),
                            self::field('408', 'Exportaciones de servicios', 'ventas', column: 'bruto', row: 11, visibility: 'exports'),
                            self::field('418', 'Exportaciones de servicios (valor neto)', 'ventas', column: 'neto', row: 11, visibility: 'exports'),
                            self::field('409', 'Total ventas y otras operaciones (401+402+403+404+405+406+407+408+425)', 'ventas', column: 'bruto', row: 12),
                            self::field('419', 'Total ventas y otras operaciones (valor neto: 411+412+413+414+415+416+417+418+435)', 'ventas', column: 'neto', row: 12),
                            self::field('429', 'Total impuesto generado (421+422+445)', 'ventas', column: 'impuesto', row: 12),
                            self::field('431', 'Transferencias no objeto o exentas de IVA', 'ventas', column: 'bruto', row: 13),
                            self::field('441', 'Transferencias no objeto o exentas de IVA (valor neto)', 'ventas', column: 'neto', row: 13),
                            self::field('442', 'Notas de crédito tarifa 0 % por compensar próximo mes', 'ventas', column: 'neto', row: 14),
                            self::field('443', 'Notas de crédito tarifa diferente de cero por compensar próximo mes', 'ventas', column: 'bruto', row: 15, visibility: 'credit_notes'),
                            self::field('453', 'IVA de notas de crédito por compensar próximo mes', 'ventas', column: 'neto', row: 15, visibility: 'credit_notes'),
                            self::field('434', 'Ingresos por reembolso como intermediario (bruto)', 'ventas', column: 'bruto', row: 16),
                            self::field('444', 'Ingresos por reembolso como intermediario (neto)', 'ventas', column: 'neto', row: 16),
                            self::field('454', 'IVA generado en ingresos por reembolso como intermediario', 'ventas', column: 'impuesto', row: 16),
                        ],
                    ],
                    [
                        'key' => 'liquidacion',
                        'title' => 'Liquidación del IVA en el mes',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('480', 'Transferencias gravadas tarifa diferente de cero a contado este mes', 'liquidacion', row: 1, visibility: 'deferral'),
                            self::field('481', 'Transferencias gravadas tarifa diferente de cero a crédito este mes', 'liquidacion', row: 2, visibility: 'deferral'),
                            self::field('482', 'Total impuesto generado (trasládese el campo 429)', 'liquidacion', row: 3),
                            self::field('483', 'Impuesto a liquidar del mes anterior (campo 485 del período anterior)', 'liquidacion', row: 4),
                            self::field('484', 'Impuesto a liquidar en este mes (porción exigible del período)', 'liquidacion', row: 5),
                            self::field('485', 'Impuesto a liquidar en el próximo mes (482 − 484)', 'liquidacion', row: 6, visibility: 'deferral'),
                            self::field('486', 'Diferimiento o ajuste de ventas a crédito', 'liquidacion', row: 7, visibility: 'deferral'),
                            self::field('487', 'Diferimiento o ajuste de ventas a crédito (detalle)', 'liquidacion', row: 8, visibility: 'deferral'),
                            self::field('499', 'Total impuesto a liquidar en este mes (483 + 484)', 'liquidacion', row: 9),
                        ],
                    ],
                    [
                        'key' => 'contadores',
                        'title' => 'Comprobantes del período',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('111', 'Comprobantes de venta emitidos en el período', 'liquidacion', row: 1, dataType: 'count'),
                            self::field('113', 'Comprobantes de venta anulados en el período', 'liquidacion', row: 2, dataType: 'count'),
                        ],
                    ],
                ],
            ],
            [
                'key' => 'compras',
                'title' => 'Compras',
                'visibility' => null,
                'blocks' => [
                    [
                        'key' => 'resumen',
                        'title' => 'Resumen de adquisiciones y pagos',
                        'columns' => ['bruto', 'neto', 'impuesto'],
                        'fields' => [
                            self::field('500', 'Adquisiciones y pagos (excluye activos fijos) gravados tarifa diferente de cero (con derecho a crédito tributario)', 'compras', column: 'bruto', row: 1),
                            self::field('510', 'Adquisiciones y pagos (excluye activos fijos) gravados tarifa diferente de cero (con derecho a crédito tributario)', 'compras', column: 'neto', row: 1),
                            self::field('520', 'Adquisiciones y pagos (excluye activos fijos) gravados tarifa diferente de cero (con derecho a crédito tributario)', 'compras', column: 'impuesto', row: 1),
                            self::field('501', 'Adquisiciones locales de activos fijos gravados tarifa diferente de cero (con derecho a crédito tributario)', 'compras', column: 'bruto', row: 2, visibility: 'foreign_trade'),
                            self::field('511', 'Adquisiciones locales de activos fijos gravados tarifa diferente de cero (con derecho a crédito tributario)', 'compras', column: 'neto', row: 2, visibility: 'foreign_trade'),
                            self::field('521', 'Adquisiciones locales de activos fijos gravados tarifa diferente de cero (con derecho a crédito tributario)', 'compras', column: 'impuesto', row: 2, visibility: 'foreign_trade'),
                            self::field('540', 'Adquisiciones y pagos locales (excluye activos fijos) gravados con tarifa 5% (con derecho a crédito tributario)', 'compras', column: 'bruto', row: 3, visibility: 'construction'),
                            self::field('550', 'Adquisiciones y pagos locales (excluye activos fijos) gravados con tarifa 5% (con derecho a crédito tributario)', 'compras', column: 'neto', row: 3, visibility: 'construction'),
                            self::field('560', 'Adquisiciones y pagos locales (excluye activos fijos) gravados con tarifa 5% (con derecho a crédito tributario)', 'compras', column: 'impuesto', row: 3, visibility: 'construction'),
                            self::field('502', 'Otras adquisiciones y pagos gravados tarifa diferente de cero (sin derecho a crédito tributario)', 'compras', column: 'bruto', row: 4),
                            self::field('512', 'Otras adquisiciones y pagos gravados tarifa diferente de cero (sin derecho a crédito tributario)', 'compras', column: 'neto', row: 4),
                            self::field('522', 'Otras adquisiciones y pagos gravados tarifa diferente de cero (sin derecho a crédito tributario)', 'compras', column: 'impuesto', row: 4),
                            self::field('503', 'Importaciones de servicios y/o derechos gravados tarifa diferente de cero', 'compras', column: 'bruto', row: 5, visibility: 'foreign_trade'),
                            self::field('513', 'Importaciones de servicios y/o derechos gravados tarifa diferente de cero', 'compras', column: 'neto', row: 5, visibility: 'foreign_trade'),
                            self::field('523', 'Importaciones de servicios y/o derechos gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 5, visibility: 'foreign_trade'),
                            self::field('504', 'Importaciones de bienes (excluye activos fijos) gravados tarifa diferente de cero', 'compras', column: 'bruto', row: 6, visibility: 'foreign_trade'),
                            self::field('514', 'Importaciones de bienes (excluye activos fijos) gravados tarifa diferente de cero', 'compras', column: 'neto', row: 6, visibility: 'foreign_trade'),
                            self::field('524', 'Importaciones de bienes (excluye activos fijos) gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 6, visibility: 'foreign_trade'),
                            self::field('505', 'Importaciones de activos fijos gravados tarifa diferente de cero', 'compras', column: 'bruto', row: 7, visibility: 'foreign_trade'),
                            self::field('515', 'Importaciones de activos fijos gravados tarifa diferente de cero', 'compras', column: 'neto', row: 7, visibility: 'foreign_trade'),
                            self::field('525', 'Importaciones de activos fijos gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 7, visibility: 'foreign_trade'),
                            self::field('506', 'Importaciones de bienes (incluye activos fijos) gravados tarifa 0%', 'compras', column: 'bruto', row: 8, visibility: 'foreign_trade'),
                            self::field('516', 'Importaciones de bienes (incluye activos fijos) gravados tarifa 0%', 'compras', column: 'neto', row: 8, visibility: 'foreign_trade'),
                            self::field('507', 'Adquisiciones y pagos (incluye activos fijos) gravados tarifa 0%', 'compras', column: 'bruto', row: 9),
                            self::field('517', 'Adquisiciones y pagos (incluye activos fijos) gravados tarifa 0%', 'compras', column: 'neto', row: 9),
                            self::field('508', 'Adquisiciones realizadas a contribuyentes RISE (hasta diciembre 2021), NEGOCIOS POPULARES (desde enero 2022)', 'compras', column: 'bruto', row: 10),
                            self::field('518', 'Adquisiciones realizadas a contribuyentes RISE (hasta diciembre 2021), NEGOCIOS POPULARES (desde enero 2022)', 'compras', column: 'neto', row: 10),
                            self::field('509', 'TOTAL ADQUISICIONES Y PAGOS', 'compras', column: 'bruto', row: 11),
                            self::field('519', 'TOTAL ADQUISICIONES Y PAGOS', 'compras', column: 'neto', row: 11),
                            self::field('529', 'TOTAL ADQUISICIONES Y PAGOS', 'compras', column: 'impuesto', row: 11),
                            self::field('531', 'Adquisiciones no objeto de IVA', 'compras', column: 'bruto', row: 12),
                            self::field('541', 'Adquisiciones no objeto de IVA', 'compras', column: 'neto', row: 12),
                            self::field('532', 'Adquisiciones exentas del pago de IVA', 'compras', column: 'bruto', row: 13),
                            self::field('542', 'Adquisiciones exentas del pago de IVA', 'compras', column: 'neto', row: 13),
                            self::field('543', 'Notas de crédito tarifa 0% por compensar próximo mes', 'compras', column: 'neto', row: 14),
                            self::field('544', 'Notas de crédito tarifa diferente de cero por compensar próximo mes', 'compras', column: 'neto', row: 15, visibility: 'credit_notes'),
                            self::field('554', 'Notas de crédito tarifa diferente de cero por compensar próximo mes', 'compras', column: 'impuesto', row: 15, visibility: 'credit_notes'),
                            self::field('535', 'Pagos netos por reembolso como intermediario / valores facturados por socios a operadoras de transporte / pagos realizados por parte de las sociedades de gestión colectiva como intermediarios (informativo)', 'compras', column: 'bruto', row: 16),
                            self::field('545', 'Pagos netos por reembolso como intermediario / valores facturados por socios a operadoras de transporte / pagos realizados por parte de las sociedades de gestión colectiva como intermediarios (informativo)', 'compras', column: 'neto', row: 16),
                            self::field('555', 'Pagos netos por reembolso como intermediario / valores facturados por socios a operadoras de transporte / pagos realizados por parte de las sociedades de gestión colectiva como intermediarios (informativo)', 'compras', column: 'impuesto', row: 16),
                            self::field('526', 'IVA generado en la diferencia entre adquisiciones y notas de crédito con distinta tarifa (ajuste en positivo al crédito tributario)', 'compras', column: 'impuesto', row: 17),
                            self::field('527', 'IVA generado en la diferencia entre adquisiciones y notas de crédito con distinta tarifa (ajuste en negativo al crédito tributario)', 'compras', column: 'impuesto', row: 18),
                            self::field('530', 'Adquisiciones locales gravadas tarifa variable', 'compras', column: 'bruto', row: 19, visibility: 'tourism'),
                            self::field('533', 'Adquisiciones locales netas gravadas tarifa variable', 'compras', column: 'neto', row: 19, visibility: 'tourism'),
                            self::field('534', 'IVA generado en adquisiciones locales gravadas tarifa variable', 'compras', column: 'impuesto', row: 19, visibility: 'tourism'),
                            self::field('565', 'IVA generado en adquisiciones locales gravadas tarifa variable o 5 % de materiales de construcción', 'compras', column: 'value', span: 3, row: 20, visibility: 'tourism'),
                        ],
                    ],
                    [
                        'key' => 'factor',
                        'title' => 'Factor de proporcionalidad y crédito tributario',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('563', 'Factor de proporcionalidad del crédito tributario conforme al formulario vigente del período', 'compras', row: 1, dataType: 'rate'),
                            self::field('564', 'Crédito tributario aplicable en este período', 'compras', row: 2),
                        ],
                    ],
                    [
                        'key' => 'contadores',
                        'title' => 'Comprobantes del período',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('115', 'Comprobantes de compra recibidos en el período', 'compras', row: 1, dataType: 'count'),
                            self::field('117', 'Comprobantes de compra anulados en el período', 'compras', row: 2, dataType: 'count'),
                            self::field('119', 'Comprobantes de retención recibidos en el período', 'compras', row: 3, dataType: 'count'),
                        ],
                    ],
                ],
            ],
            [
                'key' => 'resumen',
                'title' => 'Resumen impositivo',
                'visibility' => null,
                'blocks' => [
                    [
                        'key' => 'agente_percepcion',
                        'title' => 'Agente de percepción del impuesto al valor agregado',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('601', 'Impuesto causado (si 499 − 564 es mayor que cero)', 'resumen', row: 1),
                            self::field('602', 'Crédito tributario aplicable en este período (si 499 − 564 es menor que cero)', 'resumen', row: 2),
                            self::field('603', 'Compensación de IVA por ventas efectuadas en su totalidad con medio electrónico', 'resumen', row: 3),
                            self::field('604', 'Compensación de IVA por ventas efectuadas en zonas afectadas (Ley de Solidaridad)', 'resumen', row: 4, visibility: 'conditional'),
                            self::field('605', 'Saldo de crédito tributario del período anterior por adquisiciones e importaciones (campo 615 anterior)', 'resumen', row: 5),
                            self::field('606', 'Saldo de crédito tributario del período anterior por retenciones en la fuente de IVA (campo 617 anterior)', 'resumen', row: 6),
                            self::field('607', 'Saldo de crédito tributario del período anterior por compensación con medio electrónico (campo 618 anterior)', 'resumen', row: 7),
                            self::field('608', 'Saldo de crédito tributario del período anterior por zonas afectadas (campo 619 anterior)', 'resumen', row: 8),
                            self::field('609', 'Retenciones en la fuente de IVA que le han sido efectuadas en este período', 'resumen', row: 9),
                            self::field('622', 'IVA devuelto o descontado por adultas mayores, personas con discapacidad o otros conceptos', 'resumen', row: 10),
                            self::field('610', 'Ajuste por IVA devuelto o descontado por adquisiciones con medio electrónico', 'resumen', row: 11),
                            self::field('611', 'Ajuste por IVA devuelto o descontado en zonas afectadas (Ley de Solidaridad)', 'resumen', row: 12, visibility: 'conditional'),
                            self::field('612', 'Ajuste por IVA devuelto y rechazado imputable al crédito tributario (devoluciones)', 'resumen', row: 13),
                            self::field('613', 'Ajuste por IVA devuelto y rechazado imputable al crédito tributario (retenciones)', 'resumen', row: 14),
                            self::field('614', 'Ajuste por IVA devuelto por otras instituciones del sector público', 'resumen', row: 15),
                            self::field('615', 'Saldo de crédito tributario para el próximo período por adquisiciones e importaciones', 'resumen', row: 16),
                            self::field('617', 'Saldo de crédito tributario para el próximo período por retenciones en la fuente de IVA', 'resumen', row: 17),
                            self::field('618', 'Saldo de crédito tributario para el próximo período por compensación con medio electrónico', 'resumen', row: 18),
                            self::field('619', 'Saldo de crédito tributario para el próximo período por zonas afectadas (Ley de Solidaridad)', 'resumen', row: 19),
                            self::field('620', 'Subtotal a pagar (601 − 602 − 603 − 604 − 605 − 606 − 607 − 608 − 623 − 609 − 622 + 610 + 611 + 612 + 613 + 614)', 'resumen', row: 20),
                            self::field('621', 'IVA presuntivo de salas de juego y otros juegos de azar (ejercicios anteriores a 2013)', 'resumen', row: 21, visibility: 'conditional'),
                            self::field('623', 'IVA pagado y no compensado que se carga al gasto', 'resumen', row: 22, visibility: 'conditional'),
                            self::field('624', 'IVA pagado y no compensado que se carga al gasto (detalle 2)', 'resumen', row: 23, visibility: 'conditional'),
                            self::field('625', 'IVA pagado y no compensado que se carga al gasto (detalle 3)', 'resumen', row: 24, visibility: 'conditional'),
                            self::field('699', 'Total impuesto a pagar por percepción y retenciones efectuadas en ventas (620 + 621)', 'resumen', row: 25),
                        ],
                    ],
                ],
            ],
            [
                'key' => 'devolucion_isd',
                'title' => 'Devolución ISD por exportaciones',
                'visibility' => 'exports',
                'blocks' => [
                    [
                        'key' => 'isd',
                        'title' => 'Impuesto a la salida de divisas a efectos de devolución a exportadores habituales de bienes',
                        'columns' => ['valor', 'isd_pagado'],
                        'fields' => [
                            self::field('700', 'Importaciones de materias primas, insumos y bienes de capital incorporados a procesos productivos de bienes exportados — valor', 'retencion', column: 'valor', span: 1, row: 1, visibility: 'exports'),
                            self::field('701', 'Importaciones de materias primas, insumos y bienes de capital incorporados a procesos productivos de bienes exportados — ISD pagado', 'retencion', column: 'isd_pagado', span: 1, row: 1, visibility: 'exports'),
                            self::field('702', 'Proporción del ingreso neto de divisas del exterior respecto del total de exportaciones netas de bienes — porcentaje', 'retencion', column: 'valor', span: 2, row: 2, dataType: 'rate', visibility: 'exports'),
                        ],
                    ],
                ],
            ],
            [
                'key' => 'retenciones',
                'title' => 'Retenciones',
                'visibility' => 'retentions',
                'blocks' => [
                    [
                        'key' => 'agente_retencion',
                        'title' => 'Agente de retención del impuesto al valor agregado',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('721', 'Retención del 10 %', 'retencion', row: 1),
                            self::field('723', 'Retención del 20 %', 'retencion', row: 2),
                            self::field('725', 'Retención del 30 %', 'retencion', row: 3),
                            self::field('727', 'Retención del 50 %', 'retencion', row: 4),
                            self::field('729', 'Retención del 70 %', 'retencion', row: 5),
                            self::field('731', 'Retención del 100 %', 'retencion', row: 6),
                            self::field('799', 'Total impuesto retenido (721+723+725+727+729+731)', 'retencion', row: 7),
                            self::field('800', 'Devolución provisional de IVA mediante compensación con retenciones efectuadas', 'retencion', row: 8),
                            self::field('801', 'Total impuesto a pagar por retención (799 − 800 − 802)', 'retencion', row: 9),
                            self::field('802', 'Compensación con retenciones (límite legal)', 'retencion', row: 10, visibility: 'conditional'),
                        ],
                    ],
                ],
            ],
            [
                'key' => 'pago',
                'title' => 'Totales',
                'visibility' => null,
                'blocks' => [
                    [
                        'key' => 'consolidado',
                        'title' => 'Total consolidado y pago',
                        'columns' => ['value'],
                        'fields' => [
                            self::field('859', 'Total consolidado de impuesto al valor agregado (699 + 801)', 'pago', row: 1),
                            self::field('890', 'Pago previo', 'pago', row: 2, manual: true, visibility: 'substitute'),
                            self::field('897', 'Interés (imputación al pago en declaraciones sustitutivas)', 'pago', row: 3, manual: true, visibility: 'substitute'),
                            self::field('898', 'Impuesto (imputación al pago en declaraciones sustitutivas)', 'pago', row: 4, manual: true, visibility: 'substitute'),
                            self::field('899', 'Multa (imputación al pago en declaraciones sustitutivas)', 'pago', row: 5, manual: true, visibility: 'substitute'),
                            self::field('902', 'Total impuesto a pagar (859 − 890)', 'pago', row: 6),
                            self::field('903', 'Interés por mora', 'pago', row: 7, manual: true, visibility: 'substitute'),
                            self::field('904', 'Multa', 'pago', row: 8, manual: true, visibility: 'substitute'),
                            self::field('907', 'Total pagado mediante notas de crédito', 'pago', row: 9, manual: true, visibility: 'substitute'),
                            self::field('999', 'Total pagado', 'pago', row: 10, visibility: 'substitute'),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Casilleros que el SRI no exige: filas en gris de la grilla oficial.
     *
     * No son campos bloqueados: el contribuyente los edita cuando su perfil
     * los requiere, o el SRI los calcula. Se agrupan por el acordeón al que
     * pertenecen para decidir si la fila se dibuja según el perfil del período.
     *
     * @var list<string>
     */
    private const MUTED_FIELDS = [
        // Ventas
        '402', '425', '424', '404', '406', '408', '442', '434',
        // Liquidación
        '483',
        // Compras
        '501', '540', '503', '505', '527', '507', '532', '544', '535', '563',
        // Resumen impositivo
        '602', '605', '607', '608', '622', '614', '615', '618',
        // Comprobantes
        '119',
    ];

    /**
     * Casilleros grises que dependen de una pregunta del perfil.
     *
     * Cada uno se dibuja solo cuando el perfil habilita su bloque; en los demás
     * perfiles el SRI no lo exige y la fila gris de la réplica desaparece.
     *
     * @var array<int|string, string>
     */
    private const MUTED_VISIBILITY = [
        // Ventas
        '402' => 'foreign_trade',
        '424' => 'credit_notes',
        '404' => 'foreign_trade',
        '406' => 'foreign_trade',
        '408' => 'exports',
        '442' => 'credit_notes',
        '434' => 'conditional',
        // Liquidación
        '483' => 'deferral',
        // Compras
        '501' => 'foreign_trade',
        '503' => 'foreign_trade',
        '505' => 'foreign_trade',
        '527' => 'credit_notes',
        '507' => 'foreign_trade',
        '532' => 'conditional',
        '544' => 'credit_notes',
        '535' => 'conditional',
        // Resumen impositivo
        '602' => 'conditional',
        '605' => 'conditional',
        '607' => 'conditional',
        '608' => 'conditional',
        '622' => 'conditional',
        '614' => 'conditional',
        '615' => 'conditional',
        '618' => 'conditional',
        // Comprobantes
        '119' => 'withholdings',
    ];

    /**
     * Casilleros bloqueados en el formulario: los totales en naranja.
     *
     * El SRI los calcula y no deja editarlos; el resto de casilleros —incluidos
     * los grises— son editables cuando el período está abierto.
     *
     * @var list<string>
     */
    private const LOCKED_FIELDS = [
        '409', '419', '429',
        '499',
        '509', '519', '529',
        '699',
        '801',
        '902',
    ];

    /**
     * Casilleros de arrastre de la declaración cerrada anterior (F5-09f).
     *
     * Se copian del período anterior y no se editan en el actual. Si no hay
     * declaración previa local, el contador puede confirmarlos por override
     * (salvo que se bloquee la edición desde el borrador); por eso la regla de
     * solo lectura vive en el borrador (`readonly`) y no en la lista de
     * bloqueados de edición.
     *
     * @var list<string>
     */
    public const CARRY_FORWARD_FIELDS = ['483', '605', '606', '607', '608'];

    public static function isEditableField(string $field): bool
    {
        return self::hasField($field) && ! in_array($field, self::LOCKED_FIELDS, true);
    }

    /**
     * Casilleros de la declaración sustitutiva.
     *
     * El SRI solo los habilita cuando la declaración reemplaza a otra
     * presentada dentro de los plazos permitidos: pago previo, imputaciones y
     * valores pagados con notas de crédito, intereses y multas.
     *
     * @var list<string>
     */
    private const SUBSTITUTE_FIELDS = [
        '890', '897', '898', '899', '903', '904', '907', '999',
    ];

    /**
     * Distribución exacta del formulario oficial del SRI, fila por fila.
     *
     * `groups()` mantiene el contrato histórico (bloques y códigos de campo);
     * este layout agrega la capa visual: títulos de sección, subtítulos,
     * filas de totales, textos exactos, textos auxiliares entre paréntesis,
     * valores sugeridos y la posición de cada casillero en la grilla. La UI
     * lo usa para reproducir el formulario del SRI sin inventar agrupaciones.
     *
     * `style`: `normal` (editable/calculado), `total` (naranja), `subtotal`
     * (gris claro con cifra en negrita), `bar` (barra azul oscura) y `label`
     * (fila de subtítulo sin casillero). `muted` reproduce las filas grises
     * del SRI (casilleros no obligatorios que el contribuyente edita si su
     * perfil los exige). `hidden_unless_visible` oculta la fila cuando el perfil
     * del período o el tipo de declaración no la habilita (casilleros
     * condicionales que el SRI no dibuja).
     *
     * @return list<array{
     *     key: string,
     *     title: string,
     *     note: string|null,
     *     visibility: string|null,
     *     blocks: list<array<string, mixed>>
     * }>
     */
    public static function layout(): array
    {
        return [
            self::layoutGroup(
                'tarifa_variable',
                'TARIFA VARIABLE DE IVA PARA ACTIVIDADES TURÍSTICAS',
                null,
                'tourism',
                [
                    self::layoutBlock('tarifa_variable', 'TARIFA VARIABLE DE IVA PARA ACTIVIDADES TURÍSTICAS', 'single', [
                        self::valueRow('tarifa', 'Tarifa reducida seleccionada (turismo / tarifa variable)', '203'),
                        self::valueRow('ventas_brutas', 'Ventas locales gravadas tarifa variable', '410'),
                        self::valueRow('ventas_netas', 'Ventas locales netas gravadas tarifa variable', '430'),
                        self::valueRow('credito', 'Ventas netas con tarifa variable que dan derecho a crédito (numerador del factor 563)', '420'),
                    ]),
                ],
            ),
            self::layoutGroup(
                'ventas',
                'VENTAS',
                'El valor de ventas que se muestra en Información Fiscal proviene de Facturación Electrónica, y corresponde al total de sus transacciones; distribuya este valor en los casilleros de acuerdo a su necesidad.',
                null,
                [
                    self::layoutBlock('resumen', 'RESUMEN DE VENTAS Y OTRAS OPERACIONES DEL PERÍODO QUE DECLARA', 'table', [
                        self::moneyRow('ventas_locales_gravadas', 'Ventas locales (excluye activos fijos) gravadas tarifa diferente de cero', '401', '411', '421'),
                        self::moneyRow('ventas_activos_gravadas', 'Ventas de activos fijos gravadas tarifa diferente de cero', '402', '412', '422'),
                        self::moneyRow('ventas_tarifa_cinco', 'Ventas locales (excluye activos fijos) gravadas tarifa 5%', '425', '435', '445'),
                        self::moneyRow('iva_diferencia_pagar', 'IVA generado en la diferencia entre ventas y notas de crédito con distinta tarifa (ajuste a pagar)', null, null, '423'),
                        self::moneyRow('iva_diferencia_favor', 'IVA generado en la diferencia entre ventas y notas de crédito con distinta tarifa (ajuste a favor)', null, null, '424'),
                        self::moneyRow('ventas_cero_sin_derecho', 'Ventas locales (excluye activos fijos) gravadas tarifa 0% que no dan derecho a crédito tributario', '403', '413', null),
                        self::moneyRow('activos_cero_sin_derecho', 'Ventas de activos fijos gravadas tarifa 0% que no dan derecho a crédito tributario', '404', '414', null),
                        self::moneyRow('ventas_cero_con_derecho', 'Ventas locales (excluye activos fijos) gravadas tarifa 0% que dan derecho a crédito tributario', '405', '415', null),
                        self::moneyRow('activos_cero_con_derecho', 'Ventas de activos fijos gravadas tarifa 0% que dan derecho a crédito tributario', '406', '416', null),
                        self::moneyRow('exportaciones_bienes', 'Exportaciones de bienes', '407', '417', null),
                        self::moneyRow('exportaciones_servicios', 'Exportaciones de servicios y/o derechos', '408', '418', null),
                        self::moneyRow('total_ventas', 'TOTAL VENTAS Y OTRAS OPERACIONES', '409', '419', '429', style: 'total', bold: true),
                        self::moneyRow('transferencias', 'Transferencias de bienes y prestación de servicios no objeto o exentos de IVA', '431', '441', null),
                        self::moneyRow('nc_cero', 'Notas de crédito tarifa 0% por compensar próximo mes', null, '442', null),
                        self::moneyRow('nc_tarifa', 'Notas de crédito tarifa diferente de cero por compensar próximo mes', null, '443', '453'),
                        self::moneyRow('reembolsos', 'Ingresos por reembolso como intermediario / valores facturados por operadoras de transporte / ingresos obtenidos por parte de las sociedades de gestión colectiva como intermediarios (informativo)', '434', '444', '454'),
                    ]),
                    self::layoutBlock('liquidacion', 'LIQUIDACIÓN DEL IVA EN EL MES', 'single', [
                        self::valueRow('total_impuesto_generado', 'Total impuesto generado', '482', hint: '(trasládese campo 429)'),
                        self::valueRow('meses_anteriores', 'Impuesto ventas netas a liquidar meses anteriores incluye activos fijos', '483', hint: '(verificar que el valor corresponda al campo 485 por ventas a crédito de períodos anteriores)'),
                        self::valueRow('impuesto_mes', 'Impuesto a liquidar en este mes', '484'),
                        self::valueRow('total_liquidar', 'TOTAL IMPUESTO A LIQUIDAR EN ESTE MES', '499', hint: '(483+484)', style: 'total', bold: true),
                        self::valueRow('contado', 'Transferencias gravadas tarifa diferente de cero a contado este mes', '480', hiddenUnlessVisible: true),
                        self::valueRow('credito', 'Transferencias gravadas tarifa diferente de cero a crédito este mes', '481', hiddenUnlessVisible: true),
                        self::valueRow('diferido', 'Impuesto a liquidar en el próximo mes (482 − 484)', '485', hiddenUnlessVisible: true),
                        self::valueRow('diferimiento', 'Diferimiento o ajuste de ventas a crédito', '486', hiddenUnlessVisible: true),
                        self::valueRow('diferimiento_detalle', 'Diferimiento o ajuste de ventas a crédito (detalle)', '487', hiddenUnlessVisible: true),
                    ]),
                    self::layoutBlock('contadores', null, 'counts', [
                        self::countRow(
                            'comprobantes_venta',
                            ['label' => 'Total comprobantes de venta emitidos', 'field' => '111'],
                            ['label' => 'Total comprobantes de venta anulados', 'field' => '113'],
                        ),
                    ]),
                ],
            ),
            self::layoutGroup(
                'compras',
                'COMPRAS',
                'El valor de compras que se muestra en Información Fiscal proviene de Facturación Electrónica, y corresponde al total de sus adquisiciones; distribuya este valor en los casilleros de acuerdo a su necesidad. Recuerde verificar que estos valores sean exclusivamente de su actividad económica.',
                null,
                [
                    self::layoutBlock('resumen', 'RESUMEN DE ADQUISICIONES Y PAGOS DEL PERÍODO QUE DECLARA', 'table', [
                        self::moneyRow('adquisiciones_gravadas', 'Adquisiciones y pagos (excluye activos fijos) gravados tarifa diferente de cero (con derecho a crédito tributario)', '500', '510', '520'),
                        self::moneyRow('activos_gravadas', 'Adquisiciones locales de activos fijos gravados tarifa diferente de cero (con derecho a crédito tributario)', '501', '511', '521'),
                        self::moneyRow('adquisiciones_tarifa_cinco', 'Adquisiciones y pagos locales (excluye activos fijos) gravados con tarifa 5% (con derecho a crédito tributario)', '540', '550', '560'),
                        self::moneyRow('otras_gravadas', 'Otras adquisiciones y pagos gravados tarifa diferente de cero (sin derecho a crédito tributario)', '502', '512', '522'),
                        self::moneyRow('importaciones_servicios', 'Importaciones de servicios y/o derechos gravados tarifa diferente de cero', '503', '513', '523'),
                        self::moneyRow('importaciones_bienes', 'Importaciones de bienes (excluye activos fijos) gravados tarifa diferente de cero', '504', '514', '524'),
                        self::moneyRow('importaciones_activos', 'Importaciones de activos fijos gravados tarifa diferente de cero', '505', '515', '525'),
                        self::moneyRow('iva_diferencia_positivo', 'IVA generado en la diferencia entre adquisiciones y notas de crédito con distinta tarifa (ajuste en positivo al crédito tributario)', null, null, '526'),
                        self::moneyRow('iva_diferencia_negativo', 'IVA generado en la diferencia entre adquisiciones y notas de crédito con distinta tarifa (ajuste en negativo al crédito tributario)', null, null, '527'),
                        self::moneyRow('importaciones_cero', 'Importaciones de bienes (incluye activos fijos) gravados tarifa 0%', '506', '516', null),
                        self::moneyRow('adquisiciones_cero', 'Adquisiciones y pagos (incluye activos fijos) gravados tarifa 0%', '507', '517', null),
                        self::moneyRow('rise', 'Adquisiciones realizadas a contribuyentes RISE (hasta diciembre 2021), NEGOCIOS POPULARES (desde enero 2022)', '508', '518', null),
                        self::moneyRow('total_adquisiciones', 'TOTAL ADQUISICIONES Y PAGOS', '509', '519', '529', style: 'total', bold: true),
                        self::moneyRow('no_objeto', 'Adquisiciones no objeto de IVA', '531', '541', null),
                        self::moneyRow('exentas', 'Adquisiciones exentas del pago de IVA', '532', '542', null),
                        self::moneyRow('nc_cero', 'Notas de crédito tarifa 0% por compensar próximo mes', null, '543', null),
                        self::moneyRow('nc_tarifa', 'Notas de crédito tarifa diferente de cero por compensar próximo mes', null, '544', '554'),
                        self::moneyRow('reembolsos', 'Pagos netos por reembolso como intermediario / valores facturados por socios a operadoras de transporte / pagos realizados por parte de las sociedades de gestión colectiva como intermediarios (informativo)', '535', '545', '555'),
                    ]),
                    self::layoutBlock('factor', null, 'single', [
                        self::valueRow('factor', 'Factor de proporcionalidad para crédito tributario', '563', hint: '(411+412+420+435+415+416+417+418) / 419'),
                        self::valueRow('credito', 'Crédito tributario aplicable en este período (de acuerdo al factor de proporcionalidad o a su contabilidad) (520+521+534+560+523+524+525+526-527) x 563', '564', bold: true, suggested: true),
                    ]),
                    self::layoutBlock('contadores', null, 'counts', [
                        self::countRow(
                            'comprobantes_compra',
                            ['label' => 'Total comprobantes de venta recibidos por adquisiciones y pagos (excepto notas de venta)', 'field' => '115'],
                            ['label' => 'Total notas de venta recibidas', 'field' => '117'],
                        ),
                        self::countRow(
                            'liquidaciones_compra',
                            ['label' => 'Total liquidaciones de compra emitidas (por pagos tarifa 0% de IVA, o por reembolsos en relación de dependencia)', 'field' => '119'],
                            null,
                        ),
                    ]),
                ],
            ),
            self::layoutGroup(
                'resumen',
                'RESUMEN IMPOSITIVO',
                null,
                null,
                [
                    self::layoutBlock('agente_percepcion', 'RESUMEN IMPOSITIVO: AGENTE DE PERCEPCIÓN DEL IMPUESTO AL VALOR AGREGADO', 'single', [
                        self::valueRow('impuesto_causado', 'Impuesto causado', '601', hint: '(si la diferencia de los campos 499-564 es mayor que cero)'),
                        self::valueRow('credito_aplicable', 'Crédito tributario aplicable en este período', '602', hint: '(si la diferencia de los campos 499-564 es menor que cero)'),
                        self::valueRow('compensacion', '(-) Compensación de IVA por ventas efectuadas con medio electrónico y/o IVA devuelto o descontado por transacciones realizadas con personas adultas mayores o personas con discapacidad', '603'),
                        self::valueRow('zonas_afectadas', '(-) Compensación de IVA por ventas efectuadas en zonas afectadas - Ley de solidaridad, restitución de crédito tributario en resoluciones administrativas o sentencias judiciales de última instancia', '604', hiddenUnlessVisible: true),
                        self::labelRow('saldo_anterior', '(-) Saldo crédito tributario del mes anterior'),
                        self::valueRow('saldo_adquisiciones', 'Por adquisiciones e importaciones', '605', hint: '(trasládese el campo 615 de la declaración del período anterior)', indent: true),
                        self::valueRow('saldo_retenciones', 'Por retenciones en la fuente de IVA que le han sido efectuadas', '606', hint: '(trasládese el campo 617 de la declaración del período anterior)', indent: true),
                        self::valueRow('saldo_medio_electronico', 'Por compensación de IVA por ventas efectuadas con medio electrónico', '607', hint: '(trasládese el campo 618 de la declaración del período anterior)', indent: true),
                        self::valueRow('saldo_zonas', 'Por compensación de IVA por ventas efectuadas en zonas afectadas - Ley de solidaridad, restitución de crédito tributario en resoluciones administrativas o sentencias judiciales de última instancia', '608', hint: '(trasládese el campo 619 de la declaración del período anterior)', indent: true),
                        self::valueRow('retenciones', '(-) Retenciones en la fuente de IVA que le han sido efectuadas en este período', '609'),
                        self::valueRow('iva_devuelto', '(-) IVA devuelto o descontado por transacciones realizadas con personas adultas mayores o personas con discapacidad', '622'),
                        self::valueRow('ajuste_medio', '(+) Ajuste por IVA devuelto o descontado por adquisiciones efectuadas con medio electrónico', '610'),
                        self::valueRow('ajuste_zonas', '(+) Ajuste por IVA devuelto o descontado en zonas afectadas (Ley de Solidaridad)', '611', hiddenUnlessVisible: true),
                        self::valueRow('ajuste_devoluciones', '(+) Ajuste por IVA devuelto e IVA rechazado (por concepto de devoluciones de IVA), ajuste de IVA por procesos de control y otros (adquisiciones en importaciones), imputables al crédito tributario', '612'),
                        self::valueRow('ajuste_retenciones', '(+) Ajuste por IVA devuelto e IVA rechazado, ajuste de IVA por procesos de control y otros (por concepto retenciones en la fuente de IVA), imputables al crédito tributario', '613'),
                        self::valueRow('ajuste_publico', '(+) Ajuste por IVA devuelto por otras instituciones del sector público imputable al crédito tributario en el mes', '614'),
                        self::labelRow('saldo_proximo', 'Saldo crédito tributario para el próximo mes'),
                        self::valueRow('proximo_adquisiciones', 'Por adquisiciones e importaciones', '615', suggested: true, indent: true),
                        self::valueRow('proximo_retenciones', 'Por retenciones en la fuente de IVA que le han sido efectuadas', '617', suggested: true, indent: true),
                        self::valueRow('proximo_medio_electronico', 'Por compensación de IVA por ventas efectuadas con medio electrónico', '618', suggested: true, indent: true),
                        self::valueRow('proximo_zonas', 'Por compensación de IVA por ventas efectuadas en zonas afectadas - Ley de solidaridad, restitución de crédito tributario en resoluciones administrativas o sentencias judiciales de última instancia', '619', suggested: true, indent: true),
                        self::valueRow('subtotal', 'SUBTOTAL A PAGAR', '620', hint: 'Si (601-602-603-604-605-606-607-608-623-609-622+610+611+612+613+614) > 0', style: 'subtotal', bold: true),
                        self::valueRow('juegos', 'IVA presuntivo de salas de juego y otros juegos de azar (ejercicios anteriores a 2013)', '621', hiddenUnlessVisible: true),
                        self::valueRow('total_percepcion', 'TOTAL IMPUESTO A PAGAR POR PERCEPCIÓN Y RETENCIONES EFECTUADAS EN VENTAS (varios porcentajes)', '699', hint: '(620+621)', style: 'total', bold: true),
                        self::valueRow('gasto', 'IVA pagado y no compensado que se carga al gasto', '623', hiddenUnlessVisible: true),
                        self::valueRow('gasto_detalle', 'IVA pagado y no compensado que se carga al gasto (detalle 2)', '624', hiddenUnlessVisible: true),
                        self::valueRow('gasto_detalle_3', 'IVA pagado y no compensado que se carga al gasto (detalle 3)', '625', hiddenUnlessVisible: true),
                    ]),
                ],
            ),
            self::layoutGroup(
                'devolucion_isd',
                'DEVOLUCIÓN DEL IMPUESTO A LA SALIDA DE DIVISAS PARA EXPORTADORES HABITUALES DE BIENES',
                null,
                'exports',
                [
                    self::layoutBlock('isd', 'IMPUESTO A LA SALIDA DE DIVISAS A EFECTOS DE DEVOLUCIÓN A EXPORTADORES HABITUALES DE BIENES', 'single', [
                        self::valueRow('importaciones_valor', 'Importaciones de materias primas, insumos y bienes de capital incorporados a procesos productivos de bienes exportados — valor', '700'),
                        self::valueRow('isd_pagado', 'Importaciones de materias primas, insumos y bienes de capital incorporados a procesos productivos de bienes exportados — ISD pagado', '701'),
                        self::valueRow('proporcion', 'Proporción del ingreso neto de divisas del exterior respecto del total de exportaciones netas de bienes — porcentaje', '702'),
                    ]),
                ],
            ),
            self::layoutGroup(
                'retenciones',
                'RETENCIONES',
                'Ingrese datos en esta sección solamente si retuvo valores de IVA en sus compras realizadas.',
                'retentions',
                [
                    self::layoutBlock('agente_retencion', 'AGENTE DE RETENCIÓN DEL IMPUESTO AL VALOR AGREGADO', 'single', [
                        self::valueRow('retencion_10', 'Retención del 10%', '721'),
                        self::valueRow('retencion_20', 'Retención del 20%', '723'),
                        self::valueRow('retencion_30', 'Retención del 30%', '725'),
                        self::valueRow('retencion_50', 'Retención del 50%', '727'),
                        self::valueRow('retencion_70', 'Retención del 70%', '729'),
                        self::valueRow('retencion_100', 'Retención del 100%', '731'),
                        self::valueRow('total_retenido', 'TOTAL IMPUESTO RETENIDO', '799', hint: '(721+723+725+727+729+731)', bold: true),
                        self::valueRow('devolucion_provisional', 'Devolución provisional de IVA mediante compensación con retenciones efectuadas', '800'),
                        self::valueRow('total_retencion', 'TOTAL IMPUESTO A PAGAR POR RETENCIÓN', '801', hint: '(799-800-802)', style: 'total', bold: true),
                        self::valueRow('compensacion_retenciones', 'Compensación con retenciones (límite legal)', '802', hiddenUnlessVisible: true),
                    ]),
                ],
            ),
            self::layoutGroup(
                'pago',
                'TOTALES',
                null,
                null,
                [
                    self::layoutBlock('consolidado', null, 'bars', [
                        self::barRow('total_consolidado', 'TOTAL CONSOLIDADO DE IMPUESTO AL VALOR AGREGADO', '859', hint: '(699+801)'),
                        self::barRow('valores_pagar', 'VALORES A PAGAR (luego de imputación al pago en declaraciones sustitutivas)', null, visibility: 'substitute'),
                        self::barRow('total_pagar', 'TOTAL IMPUESTO A PAGAR', '902', hint: '(859-890)', style: 'total', bold: true),
                        self::barRow('pago_previo', 'Pago previo', '890', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('interes_sustitutiva', 'Interés (imputación al pago en declaraciones sustitutivas)', '897', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('impuesto_sustitutiva', 'Impuesto (imputación al pago en declaraciones sustitutivas)', '898', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('multa_sustitutiva', 'Multa (imputación al pago en declaraciones sustitutivas)', '899', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('interes_mora', 'Interés por mora', '903', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('multa', 'Multa', '904', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('notas_credito', 'Total pagado mediante notas de crédito', '907', hiddenUnlessVisible: true, visibility: 'substitute'),
                        self::barRow('total_pagado', 'Total pagado', '999', hiddenUnlessVisible: true, visibility: 'substitute'),
                    ]),
                ],
            ),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return array{
     *     key: string,
     *     title: string,
     *     note: string|null,
     *     visibility: string|null,
     *     blocks: list<array<string, mixed>>
     * }
     */
    private static function layoutGroup(
        string $key,
        string $title,
        ?string $note,
        ?string $visibility,
        array $blocks,
    ): array {
        return [
            'key' => $key,
            'title' => $title,
            'note' => $note,
            'visibility' => $visibility,
            'blocks' => $blocks,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private static function layoutBlock(
        string $key,
        ?string $title,
        string $kind,
        array $rows,
    ): array {
        return [
            'key' => $key,
            'title' => $title,
            'kind' => $kind,
            'columns' => $kind === 'table' ? self::MONEY_COLUMNS : self::SINGLE_COLUMN,
            'rows' => $rows,
        ];
    }

    /**
     * Fila de la grilla de ventas/compras: bruto, neto e impuesto.
     *
     * @return array<string, mixed>
     */
    private static function moneyRow(
        string $key,
        string $label,
        ?string $bruto,
        ?string $neto,
        ?string $impuesto,
        string $style = 'normal',
        ?string $hint = null,
        bool $bold = false,
        bool $suggested = false,
        bool $hiddenUnlessVisible = false,
    ): array {
        return self::layoutRow(
            $key,
            $label,
            [$bruto, $neto, $impuesto],
            $style,
            $hint,
            $bold,
            $suggested,
            false,
            $hiddenUnlessVisible,
        );
    }

    /**
     * Fila de un bloque de una sola columna (liquidación, resumen, retenciones).
     *
     * @return array<string, mixed>
     */
    private static function valueRow(
        string $key,
        string $label,
        string $field,
        ?string $hint = null,
        string $style = 'normal',
        bool $bold = false,
        bool $suggested = false,
        bool $indent = false,
        bool $hiddenUnlessVisible = false,
    ): array {
        return self::layoutRow(
            $key,
            $label,
            [$field],
            $style,
            $hint,
            $bold,
            $suggested,
            $indent,
            $hiddenUnlessVisible,
        );
    }

    /**
     * Fila de subtítulo sin casillero (por ejemplo, «Saldo crédito tributario»).
     *
     * @return array<string, mixed>
     */
    private static function labelRow(string $key, string $label): array
    {
        return self::layoutRow($key, $label, [], 'label');
    }

    /**
     * Barra azul de totales (TOTALES) con su casillero al extremo derecho.
     *
     * @return array<string, mixed>
     */
    private static function barRow(
        string $key,
        string $label,
        ?string $field,
        ?string $hint = null,
        string $style = 'bar',
        bool $bold = true,
        bool $hiddenUnlessVisible = false,
        ?string $visibility = null,
    ): array {
        return self::layoutRow(
            $key,
            $label,
            $field === null ? [] : [$field],
            $style,
            $hint,
            $bold,
            false,
            false,
            $hiddenUnlessVisible,
            $visibility,
        );
    }

    /**
     * @param  list<string|null>  $cells
     * @return array<string, mixed>
     */
    private static function layoutRow(
        string $key,
        string $label,
        array $cells,
        string $style = 'normal',
        ?string $hint = null,
        bool $bold = false,
        bool $suggested = false,
        bool $indent = false,
        bool $hiddenUnlessVisible = false,
        ?string $visibility = null,
    ): array {
        $first = null;

        foreach ($cells as $cell) {
            if ($cell !== null) {
                $first = $cell;
                break;
            }
        }

        return [
            'key' => $key,
            'label' => $label,
            'cells' => $cells,
            'style' => $style,
            'hint' => $hint,
            'bold' => $bold,
            'suggested' => $suggested,
            'indent' => $indent,
            'muted' => $first !== null && in_array($first, self::MUTED_FIELDS, true),
            'hidden_unless_visible' => $hiddenUnlessVisible
                || self::isProfileDependent($first)
                || ($visibility !== null),
            'visibility' => $visibility ?? self::fieldVisibility($first),
            'locked' => $style === 'total',
        ];
    }

    /**
     * Visibilidad declarada por el casillero: la de la pregunta del perfil
     * cuando la fila es gris y condicional, o la que pasó quien construye la
     * fila. `null` significa fila siempre visible.
     */
    private static function fieldVisibility(?string $field): ?string
    {
        return $field === null ? null : (self::MUTED_VISIBILITY[$field] ?? null);
    }

    /**
     * Indica si el casillero gris depende de una pregunta del perfil.
     *
     * Los casilleros siempre presentes (sin etiqueta de visibilidad, como
     * 563 o 425) se dibujan igual, en gris como en el portal.
     */
    private static function isProfileDependent(?string $field): bool
    {
        return $field !== null && array_key_exists($field, self::MUTED_VISIBILITY);
    }

    /**
     * Visibilidad de una fila según el mapa de visibilidad del perfil.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, bool>  $visibility
     */
    public static function rowVisible(array $row, array $visibility): bool
    {
        if (($row['hidden_unless_visible'] ?? false) !== true) {
            return true;
        }

        $tag = $row['visibility'] ?? null;

        if (! is_string($tag) || $tag === '') {
            return true;
        }

        return ($visibility[$tag] ?? false) === true;
    }

    /**
     * Visibilidad reservada para los casilleros que solo aplican a
     * declaraciones sustitutivas.
     */
    public const VISIBILITY_SUBSTITUTE = 'substitute';

    /**
     * Casilleros que solo aplican a declaraciones sustitutivas.
     *
     * @return list<string>
     */
    public static function substituteFields(): array
    {
        return self::SUBSTITUTE_FIELDS;
    }

    /**
     * Fila con dos pares etiqueta/casillero (comprobantes emitidos/anulados).
     *
     * @param  array{label: string, field: string}|null  $left
     * @param  array{label: string, field: string}|null  $right
     * @return array<string, mixed>
     */
    private static function countRow(string $key, ?array $left, ?array $right): array
    {
        $fields = array_filter([$left['field'] ?? null, $right['field'] ?? null]);

        return [
            'key' => $key,
            'left' => $left,
            'right' => $right,
            'muted' => array_intersect($fields, self::MUTED_FIELDS) !== [],
        ];
    }

    /**
     * Estructura de grupos/columnas para la UI y el contrato de la API.
     *
     * Los campos se envían como códigos: el detalle (etiqueta, valor, estado,
     * visibilidad) viaja una sola vez en `lines`.
     *
     * @return list<array{
     *     key: string,
     *     title: string,
     *     visibility: string|null,
     *     blocks: list<array{key: string, title: string, columns: list<string>, fields: list<string>}>
     * }>
     */
    public static function describe(): array
    {
        return array_map(
            static fn (array $group): array => [
                'key' => $group['key'],
                'title' => $group['title'],
                'visibility' => $group['visibility'],
                'blocks' => array_map(
                    static fn (array $block): array => [
                        'key' => $block['key'],
                        'title' => $block['title'],
                        'columns' => $block['columns'],
                        'fields' => array_map(
                            static fn (array $field): string => $field['field'],
                            $block['fields'],
                        ),
                    ],
                    $group['blocks'],
                ),
            ],
            self::groups(),
        );
    }

    /**
     * Secciones históricas del cálculo, en el orden del XLS oficial.
     *
     * @return list<array{key: string, title: string, fields: list<array<string, mixed>>}>
     */
    public static function sections(): array
    {
        /** @var array<string, list<array<string, mixed>>> $grouped */
        $grouped = [];

        foreach (self::groups() as $group) {
            foreach ($group['blocks'] as $block) {
                foreach ($block['fields'] as $field) {
                    $grouped[$field['section']][] = $field;
                }
            }
        }

        $sections = [];

        foreach ($grouped as $key => $fields) {
            $sections[] = [
                'key' => $key,
                'title' => self::SECTION_TITLES[$key] ?? $key,
                'fields' => $fields,
            ];
        }

        return $sections;
    }

    /**
     * Códigos de todos los casilleros del formulario, en orden oficial.
     *
     * @return list<string>
     */
    public static function fieldCodes(): array
    {
        $codes = [];

        foreach (self::groups() as $group) {
            foreach ($group['blocks'] as $block) {
                foreach ($block['fields'] as $field) {
                    $codes[] = $field['field'];
                }
            }
        }

        return $codes;
    }

    public static function hasField(string $field): bool
    {
        return in_array($field, self::fieldCodes(), true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function field(
        string $code,
        string $label,
        string $section,
        string $column = 'value',
        int $span = 3,
        int $row = 1,
        string $dataType = 'amount',
        ?string $visibility = null,
        bool $manual = false,
    ): array {
        return [
            'field' => $code,
            'line_code' => $manual ? null : $code,
            'label' => $label,
            'data_type' => $dataType,
            'section' => $section,
            'column' => $column,
            'span' => $span,
            'row' => $row,
            'visibility' => $visibility,
        ];
    }
}
