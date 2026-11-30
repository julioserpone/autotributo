# ADR-0010 — Tablas de retención gestionadas por la contadora

- **Estado:** aceptada
- **Fecha:** 2026-11-28
- **Reemplaza parcialmente:** ADR-0005 (catálogos fiscales versionados), solo para
  `retention_rates`.

## Contexto

ADR-0005 y `FiscalCatalogPolicy` establecieron que los catálogos fiscales se
publican **solo por despliegue** (`catalogs:import`, `FiscalCatalogSeeder`), nunca
desde la aplicación, porque una tarifa mal cargada alteraría impuestos ya
declarados.

La revisión de la contadora del 2026-11-28 mostró dos hechos que rompen ese
supuesto:

1. El SRI publica tablas de retención con una cadencia propia (ya existe una
   tabla para agosto 2026 que el SRI todavía no publica). Cada publicación
   requeriría un PR y un despliegue, y entre tanto la base queda desactualizada.
2. La tabla vigente tiene 127 conceptos, de los cuales 48 dependen del caso
   (CDI, tipo de pago, tipo de beneficiario). Cargarlos a mano en código es
   propenso a error y no es revisable por quien los usa.

## Decisión

Las **tablas de retención** (`retention_rates`) pasan a ser datos gestionados
por la contadora desde la aplicación. El resto de los catálogos
(`tax_rates`, `form_lines`, `personal_expense_caps`) sigue publicándose por
despliegue.

La decisión se toma con cuatro garantías que cubren el riesgo original:

1. **Inmutabilidad.** Una tabla activada no se edita. Se reemplaza por una
   versión nueva que deja la anterior en `superseded`.
2. **Vigencia por fecha de documento.** La tarifa se resuelve con la fecha de
   emisión del comprobante, nunca con `now()`. Una tabla futura no afecta
   períodos anteriores.
3. **Guarda de períodos cerrados.** No se puede activar ni eliminar una tabla
   cuya vigencia alcance un período fiscal cerrado.
4. **Auditoría.** Se guarda quién cargó, quién activó, cuándo, el checksum del
   archivo y el diff contra la versión anterior.

Además, una tabla por mes, año y tipo de impuesto: el sistema rechaza crear dos.

## Consecuencias

- Nueva habilidad `catalogs.manage` (`Owner`, `Accountant`).
- `FiscalCatalogPolicy` gana `manage()` y su docblock deja de afirmar que no hay
  escritura por API.
- `SyncFiscalCatalogs` deja de cargar `retention_rates`; la carga inicial pasa
  por `RetentionTableSeeder` con las tablas 2024-2026.
- Los tests que creaban `RetentionRate` sueltos deben asociarlos a una tabla.
- El riesgo residual es que la contadora active una tabla equivocada. Se mitiga
  con el preview y el diff obligatorios antes de activar, y con la
  reversibilidad (eliminar y volver a cargar) mientras no haya períodos
  cerrados.
