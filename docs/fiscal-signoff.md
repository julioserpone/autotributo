# Fiscal sign-off

Registro de validación de cálculos, catálogos y formularios por parte del contador asesor. **Ninguna fase fiscal se cierra sin aprobación registrada.**

## Reglas

- Cada cambio en catálogos (tarifas, casilleros, retenciones, topes) requiere una entrada.
- La validación se hace contra la ficha técnica vigente del SRI y una hoja de cálculo independiente.
- Se registra el escenario, el resultado del sistema, el resultado manual y la diferencia (debe ser 0,00).
- Un período ya declarado no se altera; cualquier corrección genera una nueva versión de la declaración.
- El flujo `/fiscal-signoffs` guarda aprobaciones internas autenticadas por etapa y versión, con huella SHA-256, usuario, fecha y observaciones. Una modificación de la etapa requiere una nueva revisión; el historial no se sobrescribe.
- La interfaz ofrece una guía general, una lista de comprobación por etapa en lenguaje contable y un visor controlado de archivos fuente para las etapas que lo requieren. Solo `owner` y `accountant` pueden abrir archivos incluidos en el allowlist backend; no se exponen rutas del sistema, archivos arbitrarios ni credenciales. La guía advierte cuando el resumen no incluye evidencia suficiente.
- La guía no sustituye la evidencia: actualmente no adjunta todas las tablas ATS, cálculos independientes ni impuestos por línea de comprobante. No se debe registrar un OK basándose únicamente en el resumen de una tarjeta.
- La aprobación de la aplicación es evidencia interna y **no es una firma electrónica con validez legal**. El registro detallado de cada decisión vive en `fiscal_signoff_reviews`; esta tabla conserva el inventario de escenarios y su estado de validación.

## Registro

| Fecha | Versión | Módulo | Escenario | Resultado sistema | Resultado manual | Diferencia | Fuente oficial | Validado por |
|---|---|---|---|---|---|---|---|---|
| 2026-10-22 | v0 (pendiente) | Formulario 104 | Ventas 15 % + compras con crédito | — | — | — | Ficha técnica SRI (pendiente de adjuntar) | — |
| 2026-10-22 | v0 (pendiente) | Formulario 103 | Retenciones IR e IVA | — | — | — | Ficha técnica SRI (pendiente de adjuntar) | — |
| 2026-10-22 | v0 (pendiente) | Formulario 102 | Topes de gastos personales | — | — | — | Tabla anual (pendiente de adjuntar) | — |
| 2026-10-22 | v0 (pendiente) | Tarifas IVA | 0 %, 5 %, 12 % histórico, 15 % | — | — | — | Resolución SRI (pendiente de adjuntar) | — |
| 2026-11-03 | v1 | Importación SRI / Formulario 103 | Exclusión de líneas de retención sin clasificación de los agregados y del borrador del Formulario 103 | Regla implementada y cubierta por pruebas | Criterio aprobado por Patricia Luzardo; evidencia conservada externamente | N/A (aprobación de criterio, no conciliación cuantitativa) | N/A para este criterio; evidencia contable externa no versionada | Patricia Luzardo |
| 2026-11-13 | v1 (pendiente) | Catálogos F3-01 | IVA 0/5/12/14/15 %, retenciones IR/IVA 2026, casilleros base 104 y topes 2026 | `catalogs:validate` OK (50 filas) | — | — | SRI/INEC; detalle por fila en `FiscalCatalogData` | — |
| 2026-11-14 | v1 (pendiente) | Categorías F3-02 | Árbol de 9 categorías y banderas `is_personal_deductible`/`is_business_deductible` | 9 categorías cargadas de forma idempotente | — | — | Criterio interno; falta contraste con ficha del SRI | — |
| 2026-11-15 | v1 (pendiente) | Proporcionalidad F3-07 | Factor de proporcionalidad IVA: ventas 0 % / ventas totales, 6 decimales HALF_UP | `factor(100,00; 300,00) = 0.250000`; `0 %` y `15 %` puros = `1.000000` y `0.000000` | — | — | Ficha técnica del 104 (pendiente de adjuntar) | — |
| 2026-11-20 | v1 (pendiente) | Riesgos F3-06 | Códigos y severidades: `TOTALS_MISMATCH` (critical), `GHOST_COMPANY` (critical), `INVALID_RUC` (warning), `DUPLICATE_SEQUENTIAL` (warning); `OUT_OF_PERIOD`, `MISSING_RETENTION` y `EXPENSE_CAP_EXCEEDED` reservados | 4 detectores activos, auto-resolución solo de riesgos técnicos objetivos, 14 tests | — | — | Criterio interno; falta contraste con ficha del SRI | — |
| 2026-11-25 | v2 (pendiente) | Casilleros del 104 (F4-09) | Reemplazo del catálogo `form_lines` del 104: los 15 casilleros anteriores no correspondían al formulario oficial (402 estaba como «tarifa 5 %» y los códigos 401/402/411/412/421/422 se habían dado de alta como vigentes desde 2024-04-01). Se sustituyen por los **88 casilleros del formulario vigente**, con etiquetas tomadas del XLS oficial (Resolución NAC-DGERCGC16-00000210) | `Form104OfficialForm` reproduce las 6 secciones del formulario (ventas 401-441, liquidación 480-499, adquisiciones 500-564, resumen impositivo 601-699, retención 721-801, pago 859-999) y `catalogs:validate` carga 88 filas | — | — | Resolución NAC-DGERCGC16-00000210 (formulario XLS oficial analizado como referencia local, no versionado). Falta confirmar las etiquetas y el mapeo de campos | — |
| 2026-11-25 | v3 (pendiente) | Agregados del 104 (F5-07) | Corrección técnica, **sin cambio de cifras fiscales**: la agrupación por `codigoPorcentaje` deja de incluir la tarifa en la clave y la tarifa se resuelve contra `tax_rates` vigente al fin del período. Afecta a cómo se agrupan los impuestos de cabecera, no a la regla de negocio | Un período con `codigoPorcentaje = 4` en facturas con `tarifa = 0` y `tarifa = 15` produce **una sola fila** con la tarifa del catálogo (15 %) y la base y el IVA sumados | — | — | Ficha técnica del comprobante del SRI (el XML no publica `<tarifa>` en `totalImpuesto` de cabecera) | — |
| 2026-11-25 | v3 (pendiente) | Alcance del 104 (F5-09) | Pendiente de firma el alcance completo del formulario: casilleros `203, 410-430, 425-453, 486-487, 503-505, 508/518, 527, 530-565, 622-625, 700-702, 802, 890-907`, cuestionario del paso 2, naturaleza IVA de los ítems y fórmula `563 = (411+412+420+415+416+417+418) / 419` | — | — | — | Guía de elaboración del IVA del SRI analizada como referencia local, no versionada | — |
| 2026-11-28 | v2 (validado) | Catálogos de tarifas y retenciones (ADR-0010) | Cinco tablas IR 2024-2026 (126+129+128+126+127 conceptos) y una de IVA (721-731), códigos ATS separados del campo 103, tarifas por caso con opciones, vigencia por fecha de documento | Tablas activadas en cadena, `catalogs:validate` OK, resolver por fecha | Tablas de la contadora (Enero 2024 → Marzo 2026) | 0,00 | Archivo «porcentajes de retención impuesto a la renta.xls» de la contadora + Guía del Formulario IVA | Contadora |
| 2026-11-28 | v2 (validado) | Proporcionalidad y crédito tributario | Fórmula oficial `563 = (411+412+415+416+417+418) / 419`, base `564 = (520+521+523+524+525+526) × 563`, 6 decimales HALF_UP | `Proportionality::creditRatio` con los casos oficiales; el borrador deja 563/564 vacíos hasta la clasificación de naturaleza IVA | Confirmado por la contadora («sí, el crédito se reparte según el porcentaje de ventas con derecho a crédito») | 0,00 | Formulario 104 oficial (fila 49) y Guía del IVA | Contadora |
| 2026-11-30 | v1 (pendiente) | Borrador 104: datos por línea y campos provisionales | 609 usa retenciones recibidas; 721–731/799 usan practicadas; 801 no asume compensación cero; ventas 0 % no se asignan automáticamente a crédito; se persiste desglose IVA por ítem, sin inferir su derecho a crédito | Pruebas de parser, persistencia y borrador 104 | — | — | XML autorizado, `SriDocumentType::tradeDirection()` y etiquetas del Formulario 104 | — |
| 2026-12-08 | v1 (pendiente) | Manual contable y numeración del 104 | Manual del contador preservado; errata de 8 casilleros contra el formulario vigente (5 %, 0 % con derecho, exportaciones, 508/518, 609/620, 801/859/890, 601/602, 563/564); matriz de reglas por casillero con origen, default y firma | Documento y errata contrastados con la guía vigente del SRI y el formulario oficial | — | — | `docs/fiscal/form-104/` (manual, errata y matriz) | — |
| 2026-12-08 | v2 (pendiente) | Manual contable v2: versiones y vigencias del 104 | Eje de versiones (`V2025_02`, `V2024_04`, `V2016`), 5 % en ventas desde abril-2024 y compras desde febrero-2025, catálogo de ruteo XML, grafo de fórmulas y campos editables. Corrige los 8 puntos de la errata | Contraste con el formulario oficial; quedan abiertos 615, 560 en 564, 499, signo de 608/610-614 y vigencia de tarifas | — | — | `docs/fiscal/form-104/manual-contable-104-referencia-v2.md` y `matriz-reglas-104.md` | — |
| 2026-12-08 | v3 (pendiente) | Especificación técnica v3: cierre de la liquidación 600 | Fija `615 = MAX(0, 602+605−608)`, `620 = MAX(0, 601−605−606−609+608−603−604−607+610…614)` y `564 = (520+521+523+524+525+526+560) × 563`; confirma el signo de 608/610-614 | Quedan parciales el 499 (fórmula y calendario de diferimiento), la regla 560 (proporcional vs. derecho pleno), la vigencia 14/13/8 y la decisión 406/416 | — | — | `docs/fiscal/form-104/especificacion-tecnica-104-v3.md` | — |

## Escenarios mínimos a validar (Fase 5)

1. Ventas al 15 % únicamente.
2. Ventas 0 % y 15 % con proporcionalidad.
3. Compras con IVA y crédito tributario.
4. Nota de crédito que ajusta una factura del período.
5. Retenciones de IVA e IR.
6. Arrastre de crédito del período anterior.
7. Período sin movimientos.
8. Cambio de tarifa a mitad de período.
9. Contribuyente RIMPE.
10. Exceso de topes de gastos personales.
11. Comprobante con totales inconsistentes (debe bloquear el cierre).
12. Exportación PDF/Excel con cifras idénticas al borrador.

## Firma

| Rol | Nombre | Fecha | Firma / aprobación |
|---|---|---|---|
| Contador asesor | | | |
| Responsable técnico | | | |
| Product owner | | | |

## Historial de cambios

| Fecha | Cambio | Autor |
|---|---|---|
| 2026-10-22 | Creación de la plantilla | — |
| 2026-11-13 | Alta de catálogos F3-01 (IVA, retenciones, casilleros 104 y topes 2026); queda pendiente la firma del contador | — |
| 2026-11-14 | Alta de categorías de gasto F3-02 y banderas de deducibilidad; queda pendiente la firma del contador | — |
| 2026-11-15 | Alta de la calculadora de proporcionalidad F3-07 (factor 6 decimales HALF_UP); queda pendiente la firma de la convención que aplica al 104 | — |
| 2026-11-20 | Alta de los códigos y severidades de riesgo de F3-06; quedan reservados `OUT_OF_PERIOD`, `MISSING_RETENTION` y `EXPENSE_CAP_EXCEEDED` hasta la firma de la convención y F5 | — |
| 2026-11-21 | Revisión de sincronización: se confirma que **no hay ninguna firma registrada**; F3 no puede cerrarse formalmente y F5-02 no debe empezar sin la convención del 104 | — |
| 2026-11-25 | Sustitución del catálogo de casilleros del 104 (F4-09) por los 88 campos del formulario oficial vigente; queda pendiente la firma de las etiquetas y del mapeo campo → cálculo | — |
| 2026-11-25 | Alta de F5-07 (confiabilidad de los agregados): cambio técnico de agrupación y resolución de tarifa, sin efecto en las cifras fiscales; se documenta para que el contador confirme que la tarifa se toma del catálogo y no del XML | — |
| 2026-11-25 | Alta de F5-09 (alcance completo del 104 a partir de la guía del SRI): **no se implementa sin firma** de los casilleros y del mapeo campo → cálculo; la copia de referencia no se versiona | — |
| 2026-12-03 | Registro del sign-off externo del criterio de exclusión de retenciones sin clasificación, limitado a agregados y Formulario 103; evidencia no incorporada al repositorio | — |

| 2026-12-08 | v4 (pendiente) | Especificación técnica v4: diferimiento, 5 % y tarifas | Cierra el bloque `480–499` con la lectura del XLS (`499 = 483 + 484`), fija la regla del `560` (`(520+521+523+524+525+526+560) × 563`, salvo `563 = 1` o `full_credit_560`), cierra el 13 % el 2024-03-31 y modela el 8 % como ventana por decreto. Restaura `406/416` | Requiere firma: `full_credit_560` por contribuyente, aplicación del diferimiento, alcance del total `409/419` con el bloque 5 %, decretos del 8 % vigentes y fórmula del `617` | — | — | `docs/fiscal/form-104/especificacion-tecnica-104-v4.md` | — |
