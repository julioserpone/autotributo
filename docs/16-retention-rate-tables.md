# 16 — Tablas de retención gestionadas por la contadora

> Plan aprobado el 2026-11-28. Sustituye, solo para `retention_rates`, la regla
> «los catálogos se publican por despliegue» de `FiscalCatalogPolicy`
> (ver `docs/adr/0010-accountant-managed-retention-tables.md`).

## 1. Contexto

La contadora revisó dos etapas de validación contable:

- `iva-and-retention-catalogs` — catálogos de tarifas y retenciones.
- `form104-proportionality` — proporcionalidad y crédito tributario.

De esa revisión salieron dos conclusiones:

1. El catálogo de retenciones de la aplicación no corresponde a la tabla oficial.
   Mezcla el **campo del Formulario 103** con el **código del Anexo (ATS)**, tiene
   tarifas de versiones anteriores y no representa los porcentajes que dependen
   del caso (CDI, tipo de pago, tipo de beneficiario).
2. La fórmula del factor de proporcionalidad estaba invertida: el casillero
   **563** mide la proporción de ventas **con derecho a crédito**, no la de
   ventas 0 %.

Además, el SRI publica tablas nuevas con una cadencia que no coincide con los
despliegues de la aplicación (ya existe una tabla para agosto 2026 que el SRI aún
no publica). Mantener los porcentajes en código obliga a un PR por publicación y
deja la base de datos desactualizada entre tanto.

## 2. Decisiones de la contadora (2026-11-28)

| Tema | Decisión |
|---|---|
| Vigencia | La tabla nueva rige desde el **primer día del mes**; la anterior sigue vigente hasta ese día |
| Número de resolución | Queda **pendiente**; no se inventa |
| Porcentajes con varias opciones | **Son por caso** (CDI, tipo de pago, beneficiario); el catálogo guarda las opciones, no una tarifa única |
| `314A-D` 10 %, `3440` 3 %, `343A` 2 %, `3480` 15 %, `3482` 5 % | Confirmados |
| Base del casillero 564 | `520 + 521 + 523 + 524 + 525 + 526`; todas son compras y generan crédito tributario |
| Casillero 563 | El crédito de compras se reparte según el porcentaje de ventas con derecho a crédito |
| Activación de una tabla futura | **Manual**, nunca automática |
| Carga de tablas | La contadora puede cargar Excel, copiar una tabla existente, actualizarla y eliminarla |

## 3. Alcance

### 3.1 Precarga 2024-2026

Se cargan las cinco tablas del archivo de la contadora:

| Tabla | Vigencia desde | Filas |
|---|---|---|
| Retenciones IR — Enero 2024 | 2024-01-01 | ver manifiesto |
| Retenciones IR — Marzo 2024 | 2024-03-01 | ver manifiesto |
| Retenciones IR — Julio 2024 | 2024-07-01 | ver manifiesto |
| Retenciones IR — Julio 2025 | 2025-07-01 | ver manifiesto |
| Retenciones IR — Marzo 2026 | 2026-03-01 | 127 |

Más una tabla de **retenciones de IVA** (`721`–`731`) con vigencia 2020-09-29,
tomada de la Guía del Formulario de IVA. Las tablas se guardan como CSV en
`storage/catalogs/retention-tables/` y se cargan con `RetentionTableSeeder`.

### 3.2 Modelo

```
retention_rate_tables   (la publicación: vigencia, estado, archivo, auditoría)
  └── retention_rates   (el concepto: código ATS, campo 103, tarifa o expresión)
        └── retention_rate_options  (las tarifas por caso)
```

- `retention_rates.retention_rate_table_id` es obligatorio para las filas nuevas.
- `valid_from` / `valid_to` de cada fila se copian de la tabla al importar; una
  validación exige que coincidan (invariante de una sola fuente de verdad).
- Único `(tax_type, effective_from)` en `retention_rate_tables`: **no puede haber
  dos tablas para el mismo mes, año y tipo de impuesto**.

### 3.3 Estados

| Estado | Significado |
|---|---|
| `draft` | Cargada, no aplica a ningún documento |
| `active` | Aplica a los documentos cuya fecha cae en su vigencia |
| `superseded` | Reemplazada por una publicación posterior |

No hay activación automática. Una tabla futura (agosto 2026) se carga en
`draft` y la contadora la activa cuando corresponde.

### 3.4 Resolución por fecha de documento

`ResolveRetentionRate::forDocument($documentDate, $taxType, $atsCode)` busca en
la tabla `active` cuyo rango contiene la **fecha de emisión del comprobante**.
Nunca usa `now()`. Si no hay tabla que cubra la fecha devuelve `null` y el
llamador debe marcar «sin tabla vigente»; no hay reutilización silenciosa de la
tabla anterior.

### 3.5 Módulo de carga

- **Subir Excel**: lee `.xls`/`.xlsx`, detecta la cabecera por nombre, el mes de
  vigencia del título «DESDE <MES> <AÑO>» y las celdas en rojo como
  «ajustado en esta publicación». Muestra un preview con el diff antes de
  escribir.
- **Copiar tabla**: crea una tabla nueva para un mes y año a partir de otra
  (por defecto, la última), para cuando el SRI aún no publica el archivo.
- **Actualizar**: reemplaza las filas de una tabla existente con un Excel nuevo,
  la devuelve a `draft` e incrementa su revisión.
- **Activar**: manual; cierra la tabla anterior el día antes.
- **Eliminar**: permitido mientras no exista un período fiscal cerrado desde su
  vigencia.

### 3.6 Permisos

Nueva habilidad `catalogs.manage` para `Owner` y `Accountant`. `Assistant` y
`Viewer` solo lectura.

## 4. Bloque de proporcionalidad

| Cambio | Detalle |
|---|---|
| `Proportionality` | `creditRatio(ventasConDerecho, totalVentas)`; se elimina `complement()` |
| `563` | `(411+412+415+416+417+418) / 419`, 6 decimales `HALF_UP`; vacío si `419 = 0` |
| `564` | `(520+521+523+524+525+526) × 563`, redondeo a centavos `HALF_UP` |
| Casilleros faltantes | se agregan `503`, `504`, `505`, `512`-`516`, `518`, `523`, `524`, `525`, `535`, `541`-`545`, `554`, `555` |
| Datos | 563 y 564 quedan `unavailable` mientras no se distingan 403/404/407/408 y la naturaleza IVA de las compras |
| UI | el texto deja de decir «ventas 0 % sobre el total» |

La confirmación de la contadora y la fórmula impresa en el formulario oficial
coinciden, así que la etapa `form104-proportionality` queda firmable.

## 5. Cierre de las dos validaciones

| Etapa | Qué se valida | Evidencia |
|---|---|---|
| `iva-and-retention-catalogs` | 5 tablas 2024-2026 precargadas, tarifas confirmadas, códigos ATS separados del campo 103, IVA `721`-`731` corregido | `RetentionTableSeeder`, tests de datos, tabla y diff en la UI |
| `form104-proportionality` | Fórmula oficial 563/564, base confirmada, casos de prueba | `ProportionalityTest`, `Form104DraftApiTest`, `docs/fiscal-signoff.md` |

Las dos etapas suben de versión para invalidar firmas anteriores y se registran
en `docs/fiscal-signoff.md` con la fecha de la revisión.

## 6. Fuera de alcance

- Motor que elige automáticamente la tarifa según CDI o tipo de pago. El catálogo
  guarda las opciones y su condición; la selección es de F5-09.
- Clasificación automática de 403/404/407/408: requiere reglas por actividad y
  contraparte, más marcado manual.
- `tax_rates`, `form_lines` y `personal_expense_caps` siguen publicándose por
  despliegue.
