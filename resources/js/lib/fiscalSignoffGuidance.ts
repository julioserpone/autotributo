export interface FiscalSignoffGuidance {
    purpose: string;
    checklist: string[];
    currentOperation: string;
    expectedOutcome: string;
    evidenceGap: string;
    sources: string[];
}

/**
 * Guía de revisión contable por etapa.
 *
 * `evidenceGap` se muestra como «Evidencia que debes revisar»: describe lo que
 * ya está incorporado y lo que sigue abierto para la etapa. Una etapa cerrada
 * conserva la nota del dato que se deja como control de declaración, no una
 * advertencia de que la aprobación es imposible.
 */
export const fiscalSignoffGuidance: Record<string, FiscalSignoffGuidance> = {
    'iva-and-retention-catalogs': {
        purpose:
            'Revisar que cada código de IVA y cada retención tenga la descripción, el porcentaje y las fechas de vigencia que corresponden al período.',
        checklist: [
            'Compara cada código ATS de IVA con su descripción y porcentaje en la Ficha Técnica vigente del SRI.',
            'Confirma que el 15 % (código 4) es la tarifa general desde el 1 de abril de 2024 y que sigue en 2026 por la Circular NAC-DGECCGC25-00006.',
            'Verifica la tabla de retención de IVA por naturaleza del pago y su casillero: bienes 10 % (721), servicios 20 % (723), personas naturales 30 % (725), mano de obra 50 % (727), honorarios 70 % (729) y liquidaciones de compra 100 % (731).',
            'Separa los códigos de porcentaje de IVA de los códigos de retención y de los números de casillero del formulario.',
            'Señala cualquier código desconocido, duplicado o con fechas que se crucen.',
        ],
        currentOperation:
            'Las tablas de retención de IR 2024-2026 y la de retención de IVA se cargan desde el módulo «Tablas de retención». El catálogo de IVA tiene una sola fila del 15 % vigente desde 2024-04-01 sin fecha de cierre, y el validador `catalogs:validate` revisa solapamientos y huecos por publicación.',
        expectedOutcome:
            'Cada código usado en un período debe corresponder a una sola descripción y porcentaje respaldados por la tabla vigente para ese período.',
        evidenceGap:
            'El 15 % para 2026 queda respaldado por la Circular NAC-DGECCGC25-00006 y ya no requiere una fila aparte de 2026. El código 10 (13 %) se conserva como nota de control técnica de 2025 sin mandar en la liquidación; la fuente primaria de una tarifa efectiva 13 % en 2025 sigue pendiente de anexar y se confirma por declaración. La tabla de retención de IVA se reingresó por naturaleza del pago.',
        sources: [
            'Ficha Técnica ATS vigente del SRI',
            'Circular SRI NAC-DGECCGC25-00006 y Resolución NAC-DGERCGC20-00000061 de retenciones de IVA',
            'Catálogo interno y `catalogs:validate`',
        ],
    },
    'expense-categories': {
        purpose:
            'Revisar que las categorías de gastos sean comprensibles y que su tratamiento como deducible o no deducible sea correcto.',
        checklist: [
            'Comprueba que cada categoría describa un tipo de gasto identificable en comprobantes reales.',
            'Revisa por separado si la categoría puede ser gasto del negocio y si puede ser deducible para fines tributarios.',
            'Busca categorías duplicadas, demasiado generales o que mezclen gastos con tratamientos distintos.',
            'Confirma que las subcategorías hereden la marca del padre como clasificación candidata y que los casos dudosos queden en revisión humana.',
            'Ten en cuenta que los activos fijos no son gasto deducible inmediato: se deprecian.',
        ],
        currentOperation:
            'Hay nueve categorías raíz y subcategorías. Las subcategorías heredan la marca del padre como candidata. Los activos fijos ya no se marcan como gasto deducible inmediato: se reconocen como propiedades, planta y equipo y su deducción llega por depreciación.',
        expectedOutcome:
            'Las categorías deben ser claras, no solaparse y tener tratamiento tributario revisado; heredar una marca organiza candidatos y no sustituye el análisis de comprobante, causalidad, actividad y uso.',
        evidenceGap:
            'La herencia y la marca de activos fijos ya están alineadas. La deducibilidad final se confirma por contribuyente y comprobante contra la resolución anual del SRI; la etapa se aprueba como criterio interno, no como ficha oficial.',
        sources: [
            'LRTI y Reglamento para la aplicación de la LRTI según el ejercicio y contribuyente',
            'Resolución anual del SRI sobre gastos personales y cargas familiares',
            'Políticas contables y evidencia de causalidad del negocio',
        ],
    },
    'form104-proportionality': {
        purpose:
            'Confirmar la fórmula del factor de proporcionalidad y cómo afecta el crédito tributario de compras en el Formulario 104.',
        checklist: [
            'Revisa la fórmula del casillero 563: (411 + 412 + 415 + 416 + 417 + 418 + 420) / 419, incluido el campo 420 de tarifa variable.',
            'Comprueba escenarios de ventas solo con tarifa general, solo con tarifa 0 % y ventas mixtas.',
            'Verifica el redondeo a 6 decimales HALF_UP y el tratamiento de un período sin ventas (factor vacío, no cero).',
            'Confirma la base del 564: (520 + 521 + 523 + 524 + 525 + 526 + 560) × 563 y el derecho pleno del 560 cuando se firma `full_credit_560`.',
        ],
        currentOperation:
            '`Proportionality` aplica el factor con Brick Math a 6 decimales HALF_UP. El contrato del 104, la matriz de reglas y la documentación ya incluyen el 420 en el numerador. El borrador no estima el factor mientras no exista clasificación de naturaleza IVA de las ventas.',
        expectedOutcome:
            'La fórmula del 563 y la aplicación al 564 coinciden con el formulario oficial: el 563 mide la proporción de ventas con derecho a crédito, no la de ventas 0 %.',
        evidenceGap:
            'El 420 quedó cerrado en contrato, código y pruebas. El 564 mantiene una decisión por declaración (derecho pleno del 560) y el borrador se completa al clasificar la naturaleza IVA de ventas y compras.',
        sources: [
            'Guía e instructivo oficial del Formulario 104 del SRI para el ejercicio',
            'LRTI art. 66 y Reglamento aplicable',
            'Cálculo manual independiente con fuentes trazables',
        ],
    },
    'fiscal-risk-rules': {
        purpose:
            'Revisar qué problemas fiscales detecta la aplicación, qué gravedad asigna y cuándo permite resolverlos automáticamente.',
        checklist: [
            'Confirma que un total distinto entre XML y comprobante se trate como crítico.',
            'Revisa que los comprobantes duplicados y los RUC inválidos se presenten como advertencias y puedan investigarse.',
            'Confirma que una empresa identificada como fantasma se trate con la gravedad adecuada y que su lista tenga fuente y fecha de actualización verificable.',
            'Distingue los hallazgos que ya se detectan de los reservados; no los presentes como controles activos.',
        ],
        currentOperation:
            'Se detectan cuatro riesgos técnicos (totales inconsistentes, empresa fantasma, RUC inválido y secuencial duplicado). Fuera de período, retención faltante y exceso de tope siguen reservados; no hay padrón de empresas fantasma versionado adjunto.',
        expectedOutcome:
            'Una inconsistencia objetiva crítica debe bloquear el cierre; las advertencias requieren revisión humana y toda lista de control externo debe tener origen, fecha y alcance.',
        evidenceGap:
            'Severidades y resolución automática son criterio interno del estudio: no existe una ficha oficial de códigos de riesgo del SRI. La lista de empresas fantasma deberá cargarse con fuente y fecha antes de usar la regla en producción.',
        sources: [
            'Hallazgos y comprobantes del período',
            'Lista del SRI de contribuyentes inexistentes o fantasma con fecha de publicación',
            'Criterios internos documentados y casos de prueba',
        ],
    },
    'form104-official-lines': {
        purpose:
            'Confirmar que la estructura y los nombres de los casilleros correspondan al Formulario 104 oficial vigente.',
        checklist: [
            'Compara nombres, números y orden de las líneas con el formulario publicado por el SRI para el período.',
            'Comprueba que 409 y 419 incluyan el bloque 5 % (425/435) y que 431/441 queden fuera del total, como en el contrato.',
            'Revisa el campo 420 como dato manual del numerador del 563, sin que se sume dos veces al 419.',
            'Comprueba que los campos manuales estén identificados y que ningún valor pendiente aparezca como cero.',
        ],
        currentOperation:
            'El formulario oficial se alinea con el contrato del motor: 117 casilleros en el catálogo y el campo 420 expuesto como dato manual que integra el numerador del 563. Las etiquetas de 409, 419, 484, 564 y 902 están rectificadas.',
        expectedOutcome:
            'Cada campo y fórmula debe coincidir con el XLS y la guía del ejercicio; el 420 entra en el numerador de 563 y no en el total 419.',
        evidenceGap:
            'El catálogo versionado tiene 88 filas de la resolución NAC-DGERCGC16-00000210; las reformas posteriores se ordenan por ruleset. La conciliación formal campo a campo con el XLS vigente de cada período queda en F5-09a y no bloquea la estructura de hoy.',
        sources: [
            'Formulario e instructivo 104 descargados del SRI para el período',
            'Resolución NAC-DGERCGC16-00000210 y reformas aplicables',
            '`Form104OfficialForm` y matriz de reglas local',
        ],
    },
    'period-aggregate-rate-resolution': {
        purpose:
            'Confirmar cómo se obtiene la tarifa correcta cuando el resumen del comprobante trae un código de porcentaje, pero no informa la tarifa numérica.',
        checklist: [
            'Comprueba que el código del comprobante se busque en el catálogo vigente para la fecha de emisión del comprobante.',
            'Revisa períodos en que cambió una tarifa y confirma que cada documento use la tarifa histórica correcta.',
            'Compara por separado base e IVA y verifica que facturas con códigos o tarifas diferentes no se mezclen.',
            'Confirma que códigos desconocidos o tasas discordantes entre el XML detallado y el catálogo queden bloqueados para revisión.',
        ],
        currentOperation:
            'El agregado resuelve la tarifa con el catálogo vigente en la fecha de emisión de cada comprobante (ADR-0005, regla 5), no al fin del período. Un código fuera de su ventana o una tarifa del XML que contradiga el catálogo queda registrado como código desconocido para revisión.',
        expectedOutcome:
            'Cada agregado conserva su código y tarifa correctos por fecha, y la suma de bases e IVA se reconcilia con los comprobantes de origen.',
        evidenceGap:
            'El fallback por fecha e intra-período ya está implementado. La conciliación cuantitativa por comprobante de la muestra del período debe acompañar la aprobación; el aviso de código desconocido se revisa en los hallazgos.',
        sources: [
            'Ficha Técnica del comprobante electrónico del SRI',
            'Catálogo de IVA oficial vigente por fecha de emisión',
            'Reporte de conciliación documento-agregado por código y tarifa',
        ],
    },
    'form104-complete-scope': {
        purpose:
            'Definir qué información debe alimentar cada grupo de casilleros del Formulario 104 y qué datos requieren ingreso manual.',
        checklist: [
            'Revisa los casilleros de ventas, compras, liquidación, crédito tributario, retenciones y pago.',
            'Separa los datos que vienen de comprobantes de los que requieren información adicional de la contadora.',
            'Confirma el tratamiento de activos fijos, notas de crédito y débito, saldos de períodos anteriores y ajustes.',
            'No apruebes una cifra repetida en casilleros distintos ni un campo pendiente presentado como cero.',
        ],
        currentOperation:
            'El borrador presenta todos los casilleros oficiales y marca «No disponible» los que dependen de clasificación, arrastre o datos manuales. Los valores confirmados por la contadora viajan con motivo, autor y fecha en `form104_line_overrides`.',
        expectedOutcome:
            'Ningún casillero sin fuente se exporta como cero; NC/ND, arrastres y de perfil se completan por override antes de presentar la declaración.',
        evidenceGap:
            'El alcance se aprueba como condicional: el detalle de las 117 líneas no se cierra hasta que la contadora firme cada casillero con datos de un período real (F5-09a). Las cinco decisiones de v4 se confirman por contribuyente y período.',
        sources: [
            'Guía y Formulario 104 oficial vigente del SRI',
            '`docs/fiscal/form-104/especificacion-tecnica-104-v4.md` y `matriz-reglas-104.md`',
            'Declaraciones anteriores y documentos soporte del contribuyente',
        ],
    },
    'ats-iva-nature-mapping': {
        purpose:
            'Definir qué significa fiscalmente cada código de IVA ATS usado en las compras y qué información adicional hace falta para clasificarlo.',
        checklist: [
            'Comprueba la descripción y tarifa de cada código en la tabla ATS vigente.',
            'No deduzcas del porcentaje si una compra da derecho a crédito tributario.',
            'Distingue compras corrientes, activos fijos y compras de uso mixto; requieren información propia.',
            'Revisa ejemplos de compras y confirma que el sistema conserve el código aplicado en cada línea del comprobante.',
        ],
        currentOperation:
            'El XML conserva el impuesto por ítem con código, tarifa, base e impuesto; no conserva ese detalle de naturaleza fiscal (derecho a crédito, activo fijo o uso mixto). El borrador marca esos casilleros como «No disponible» hasta que se clasifiquen.',
        expectedOutcome:
            'Resolver la tarifa por código y fecha, y exigir clasificación humana explícita de destino, uso, derecho a crédito y activos antes de distribuir a 500-564.',
        evidenceGap:
            'La tarifa por código y fecha ya se resuelve contra el catálogo. Los códigos 6 (no objeto) y 7 (exento) no generan crédito y el 0 % solo lo justifica si la operación está amparada. No es posible aprobar una clasificación automática completa de compras todavía. falta la captura de naturaleza por línea que alimenta el borrador (F5-09).',
        sources: [
            'Ficha Técnica Transaccional Simplificado (ATS) del SRI y esquema XML vigente',
            'XML de compras y asiento/centro de costo',
            'LRTI art. 66 y revisión del contador del contribuyente',
        ],
    },
    'ats-retention-mapping': {
        purpose:
            'Vincular los códigos de retención de IVA, sus porcentajes y vigencias con los casilleros correctos del Formulario 104.',
        checklist: [
            'Confirma que cada código se identifique como retención de IVA y no como retención de impuesto a la renta.',
            'Compara porcentaje, descripción y naturaleza del pago con la tabla oficial del ATS.',
            'Verifica la correspondencia con los casilleros 721, 723, 725, 727, 729 y 731 del formulario vigente.',
            'Prueba al menos un comprobante por porcentaje y comprueba la suma del total retenido en 799.',
        ],
        currentOperation:
            'El borrador separa retenciones recibidas (609) de practicadas (721-731 y 799). La tabla de retención de IVA se reingresó por naturaleza del pago con la correspondencia 721-731 y la resolución NAC-DGERCGC20-00000061 como fuente.',
        expectedOutcome:
            'Cada código de retención se mapea al casillero correcto, se diferencia retención de IVA de IR y los montos se concilian con el XML y el RIDE de la muestra.',
        evidenceGap:
            'La tabla está reingresada con la correspondencia correcta. La conciliación cuantitativa de la muestra de comprobantes del período debe acompañar la aprobación; no se aprueba por el nombre del catálogo.',
        sources: [
            'Ficha Técnica ATS y resolución de retenciones de IVA',
            'Formulario 104 vigente del SRI',
            'Comprobantes de retención del período',
        ],
    },
};
