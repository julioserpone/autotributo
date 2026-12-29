# Escenarios dorados (F5-08)

Fixtures sintéticos de los **12 escenarios mínimos** de validación contable
(`docs/fiscal-signoff.md` y `docs/02-implementation-plan.md` §F5-08). Cada
archivo fija un formulario completo en centavos enteros y lo usan dos suites:

- `tests/Feature/Fiscal/GoldenDeclarationExportTest.php`: compara el `payload`
  completo contra el PDF (texto extraído, no bytes) y el Excel (hojas
  `Resumen`, `Detalle` y `Comprobantes`, celda por celda) sin recalcular cifras.
- `tests/Feature/Fiscal/DeclarationExportApiTest.php`: prueba el flujo de API
  (cola `reports`, URL firmada, expiración, permisos y aislamiento) y el
  snapshot de texto del PDF en `104/export-pdf-snapshot.txt`.

## Procedencia y anonimización

- Todos los datos son **sintéticos**: RUC `1790016919001`, razón social
  `ACME EXPORTACIONES S.A.` y cifras basadas en los escenarios prácticos de la
  especificación técnica v4 del Formulario 104 y en la Directiva del contador
  del 2026-12-09. No provienen de contribuyentes reales ni contienen PII.
- Los importes se guardan en **centavos enteros** (`*_cents`); el test rechaza
  cualquier `float` en el `payload`.
- El `payload` de los escenarios 104 reprodujo el borrador estructural
  (`BuildForm104Draft`) con los valores del escenario aplicados sobre los
  casilleros correspondientes; los campos no visibles quedan como los dejó el
  borrador y los visibles conservan etiqueta, estado y nota.

## Inventario

| # | Escenario | Archivo | Formulario | Estado de revisión |
|---|---|---|---|---|
| 1 | Ventas al 15 % únicamente | `104/01-ventas-15.json` | 104 | Pendiente de firma del contador |
| 2 | Ventas 0 % y 15 % con proporcionalidad | `104/02-ventas-0-15-proporcionalidad.json` | 104 | Pendiente de firma del contador |
| 3 | Compras con IVA y crédito tributario | `104/03-compras-credito.json` | 104 | Pendiente de firma del contador |
| 4 | Nota de crédito que ajusta una factura | `104/04-nota-credito.json` | 104 | Pendiente de firma del contador |
| 5 | Retenciones de IVA e IR | `103/05-retenciones.json` | 103 | Pendiente de firma del contador |
| 6 | Arrastre de crédito del período anterior | `104/06-credito-anterior.json` | 104 | Pendiente de firma del contador |
| 7 | Período sin movimientos | `104/07-periodo-sin-movimientos.json` | 104 | Pendiente de firma del contador |
| 8 | Cambio de tarifa a mitad de período | `104/08-cambio-tarifa.json` | 104 | Pendiente de firma del contador |
| 9 | Contribuyente RIMPE | `104/09-rimpe.json` | 104 | Pendiente de firma del contador |
| 10 | Exceso de topes de gastos personales | `102/10-exceso-topes.json` | 102 | Pendiente de firma del contador |
| 11 | Comprobante con totales inconsistentes | `104/11-totales-inconsistentes.json` | 104 | Pendiente de firma del contador |
| 12 | Exportación PDF/Excel con cifras idénticas | `104/12-exportacion.json` | 104 | Pendiente de firma del contador |

Cada archivo declara su `source` (origen del escenario y cita de la
especificación o del acta) y su `review_status`. El estado inicial
`pending-accountant-review` es deliberado: el código y los fixtures están
listos, pero **la firma del contador no puede declararse sin evidencia
registrada**.

## Cómo validar y registrar la firma

1. El contador revisa cada escenario contra su cálculo manual (PDF y Excel
   generados desde la declaración persistida) y anota la diferencia.
2. Si el escenario coincide, se actualiza `review_status` a
   `approved-accountant-review` y se registra la fila en
   `docs/fiscal-signoff.md` (escenario 12 incluido) con fecha, fuente y
   responsable. Si no coincide, se corrige el cálculo/fixture y se vuelve a
   correr la suite; no se marca como aprobado.
3. `docker compose exec -T app ./vendor/bin/pest tests/Feature/Fiscal/GoldenDeclarationExportTest.php`
   debe quedar en verde. El snapshot de texto del PDF se regenera solo cuando
   cambia la plantilla o la fecha congelada (`travelTo('2026-12-29 10:00:00')`)
   y se revisa el diff antes de commitearlo.
