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
                            self::field('425', 'Ventas locales gravadas tarifa 5 % de materiales de construcción', 'ventas', column: 'bruto', row: 3, visibility: 'construction'),
                            self::field('435', 'Ventas locales netas gravadas tarifa 5 % de materiales de construcción', 'ventas', column: 'neto', row: 3, visibility: 'construction'),
                            self::field('445', 'IVA generado en ventas locales gravadas tarifa 5 % de materiales de construcción', 'ventas', column: 'impuesto', row: 3, visibility: 'construction'),
                            self::field('423', 'IVA generado en la diferencia entre ventas y notas de crédito con distinta tarifa', 'ventas', column: 'neto', row: 4),
                            self::field('424', 'Ajuste a favor por notas de crédito con tarifa mayor', 'ventas', column: 'neto', row: 5, visibility: 'credit_notes'),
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
                            self::field('500', 'Adquisiciones y pagos (excluye activos fijos) gravados tarifa diferente de cero con derecho a crédito', 'compras', column: 'bruto', row: 1),
                            self::field('510', 'Adquisiciones y pagos netos gravados tarifa diferente de cero con derecho a crédito', 'compras', column: 'neto', row: 1),
                            self::field('520', 'IVA generado en adquisiciones y pagos gravados tarifa diferente de cero con derecho a crédito', 'compras', column: 'impuesto', row: 1),
                            self::field('501', 'Adquisiciones locales de activos fijos gravados tarifa diferente de cero con derecho a crédito', 'compras', column: 'bruto', row: 2, visibility: 'foreign_trade'),
                            self::field('511', 'Adquisiciones netas de activos fijos gravadas tarifa diferente de cero con derecho a crédito', 'compras', column: 'neto', row: 2, visibility: 'foreign_trade'),
                            self::field('521', 'IVA generado en adquisiciones locales de activos fijos gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 2, visibility: 'foreign_trade'),
                            self::field('540', 'Adquisiciones locales gravadas tarifa 5 % de materiales de construcción', 'compras', column: 'bruto', row: 3, visibility: 'construction'),
                            self::field('550', 'Adquisiciones locales netas gravadas tarifa 5 % de materiales de construcción', 'compras', column: 'neto', row: 3, visibility: 'construction'),
                            self::field('560', 'IVA generado en adquisiciones locales gravadas tarifa 5 % de materiales de construcción', 'compras', column: 'impuesto', row: 3, visibility: 'construction'),
                            self::field('502', 'Otras adquisiciones y pagos gravados tarifa diferente de cero sin derecho a crédito', 'compras', column: 'bruto', row: 4),
                            self::field('512', 'Otras adquisiciones y pagos netos gravados tarifa diferente de cero sin derecho a crédito', 'compras', column: 'neto', row: 4),
                            self::field('522', 'IVA generado en otras adquisiciones gravadas sin derecho a crédito', 'compras', column: 'impuesto', row: 4),
                            self::field('503', 'Importaciones de servicios gravados tarifa diferente de cero', 'compras', column: 'bruto', row: 5, visibility: 'foreign_trade'),
                            self::field('513', 'Importaciones netas de servicios gravados tarifa diferente de cero', 'compras', column: 'neto', row: 5, visibility: 'foreign_trade'),
                            self::field('523', 'IVA generado en importaciones de servicios gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 5, visibility: 'foreign_trade'),
                            self::field('504', 'Importaciones de bienes (excluye activos fijos) gravados tarifa diferente de cero', 'compras', column: 'bruto', row: 6, visibility: 'foreign_trade'),
                            self::field('514', 'Importaciones netas de bienes (excluye activos fijos) gravados tarifa diferente de cero', 'compras', column: 'neto', row: 6, visibility: 'foreign_trade'),
                            self::field('524', 'IVA generado en importaciones de bienes (excluye activos fijos) gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 6, visibility: 'foreign_trade'),
                            self::field('505', 'Importaciones de activos fijos gravados tarifa diferente de cero', 'compras', column: 'bruto', row: 7, visibility: 'foreign_trade'),
                            self::field('515', 'Importaciones netas de activos fijos gravados tarifa diferente de cero', 'compras', column: 'neto', row: 7, visibility: 'foreign_trade'),
                            self::field('525', 'IVA generado en importaciones de activos fijos gravados tarifa diferente de cero', 'compras', column: 'impuesto', row: 7, visibility: 'foreign_trade'),
                            self::field('506', 'Importaciones de bienes (incluye activos fijos) gravados tarifa 0 %', 'compras', column: 'bruto', row: 8, visibility: 'foreign_trade'),
                            self::field('516', 'Importaciones netas de bienes (incluye activos fijos) gravados tarifa 0 %', 'compras', column: 'neto', row: 8, visibility: 'foreign_trade'),
                            self::field('507', 'Adquisiciones y pagos (incluye activos fijos) gravados tarifa 0 %', 'compras', column: 'bruto', row: 9),
                            self::field('517', 'Adquisiciones y pagos netos gravados tarifa 0 %', 'compras', column: 'neto', row: 9),
                            self::field('508', 'Adquisiciones realizadas a contribuyentes RIMPE Negocio Popular (nota de venta)', 'compras', column: 'bruto', row: 10),
                            self::field('518', 'Adquisiciones netas realizadas a contribuyentes RIMPE Negocio Popular', 'compras', column: 'neto', row: 10),
                            self::field('509', 'Total adquisiciones y pagos (500+501+502+503+504+505+506+507+508)', 'compras', column: 'bruto', row: 11),
                            self::field('519', 'Total adquisiciones y pagos (valor neto)', 'compras', column: 'neto', row: 11),
                            self::field('529', 'Total IVA generado en adquisiciones y pagos', 'compras', column: 'impuesto', row: 11),
                            self::field('531', 'Adquisiciones no objeto de IVA', 'compras', column: 'bruto', row: 12),
                            self::field('532', 'Adquisiciones no objeto de IVA (valor neto)', 'compras', column: 'neto', row: 12),
                            self::field('541', 'Adquisiciones exentas del pago de IVA', 'compras', column: 'bruto', row: 13),
                            self::field('542', 'Adquisiciones exentas del pago de IVA (valor neto)', 'compras', column: 'neto', row: 13),
                            self::field('543', 'Notas de crédito tarifa 0 % por compensar próximo mes', 'compras', column: 'neto', row: 14),
                            self::field('544', 'Notas de crédito tarifa diferente de cero por compensar próximo mes', 'compras', column: 'bruto', row: 15, visibility: 'credit_notes'),
                            self::field('554', 'Notas de crédito tarifa diferente de cero por compensar próximo mes (neto)', 'compras', column: 'neto', row: 15, visibility: 'credit_notes'),
                            self::field('535', 'Pagos por reembolso como intermediario', 'compras', column: 'bruto', row: 16),
                            self::field('545', 'Pagos netos por reembolso como intermediario (neto)', 'compras', column: 'neto', row: 16),
                            self::field('555', 'IVA generado en pagos por reembolso como intermediario', 'compras', column: 'impuesto', row: 16),
                            self::field('526', 'IVA generado en la diferencia entre adquisiciones y notas de crédito con distinta tarifa', 'compras', column: 'neto', row: 17),
                            self::field('527', 'Adquisiciones locales netas gravadas tarifa diferente de cero sin derecho a crédito', 'compras', column: 'neto', row: 18),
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
                            self::field('890', 'Pago previo', 'pago', row: 2, manual: true),
                            self::field('897', 'Interés (imputación al pago en declaraciones sustitutivas)', 'pago', row: 3, manual: true),
                            self::field('898', 'Impuesto (imputación al pago en declaraciones sustitutivas)', 'pago', row: 4, manual: true),
                            self::field('899', 'Multa (imputación al pago en declaraciones sustitutivas)', 'pago', row: 5, manual: true),
                            self::field('902', 'Total impuesto a pagar (859 − 890)', 'pago', row: 6),
                            self::field('903', 'Interés por mora', 'pago', row: 7, manual: true),
                            self::field('904', 'Multa', 'pago', row: 8, manual: true),
                            self::field('907', 'Total pagado mediante notas de crédito', 'pago', row: 9, manual: true),
                            self::field('999', 'Total pagado', 'pago', row: 10),
                        ],
                    ],
                ],
            ],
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
