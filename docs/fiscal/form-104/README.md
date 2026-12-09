# Formulario 104 · documentación contable

Documentación de referencia para la construcción automática del Formulario 104 (IVA). No reemplaza al formulario oficial del SRI ni constituye una firma contable.

## Archivos

| Archivo | Rol | Autoridad |
| :-- | :-- | :-- |
| `especificacion-tecnica-104-v4.md` | **Especificación vigente.** Consolida la v3 con el manual del contador: corrige el bloque 480–499 (etiquetas del XLS), la vigencia del 13 % y del 8 %, restaura 406/416 y agrega el contrato JSON del motor. | Referencia principal para fórmulas, vigencias y criterio contable. |
| `especificacion-tecnica-104-v3.md` | Versión anterior de la especificación. Se conserva por trazabilidad; sus defectos documentados están corregidos en la v4. | Histórica. No usar para implementar. |
| `manual-contable-104-referencia-v2.md` | Manual con el **esqueleto versionado** (`V2025_02`, `V2024_04`, `V2016`), ruteo XML, grafo de fórmulas y campos editables. | Referencia del ruteo XML. |
| `manual-contable-104-referencia.md` | Versión 1 del manual, conservada solo para trazabilidad. Usa la numeración anterior y no debe transcribirse. | Histórica. No usar. |
| `errata-contador-104.md` / `.pdf` | Estado de las ocho correcciones de numeración y de los cinco puntos abiertos, actualizado contra la v4. | Vinculante una vez confirmada. |
| `matriz-reglas-104.md` | Una fila por casillero con origen (XML, fórmula, criterio, externo, no aplica), dependencias, default y firma. Incluye la selección de versión por período y las vigencias de tarifas. | Contrato de cálculo para el motor y la UI. |

## Precedencia

1. Formulario oficial vigente del SRI (Resolución NAC-DGERCGC16-00000210 y guía de llenado).
2. `errata-contador-104.md` (correcciones acordadas y puntos abiertos).
3. `matriz-reglas-104.md` (implementación).
4. `especificacion-tecnica-104-v4.md` (fórmulas, vigencias y criterio contable vigentes).
5. `manual-contable-104-referencia-v2.md` (ruteo XML).
6. `especificacion-tecnica-104-v3.md` y `manual-contable-104-referencia.md` (solo históricas).

## Eje de versiones

El motor no debe tener una sola estructura de casilleros. Debe resolver el ruleset por período:

| Ruleset | Desde | Hasta | Particularidad |
| :-- | :-- | :-- | :-- |
| `FORM_104_V2025_02_CURRENT` | 2025-02-01 | vigente | 5 % en ventas (`425/435/445`) y compras (`540/550/560`) |
| `FORM_104_V2024_04_TO_2025_01` | 2024-04-01 | 2025-01-31 | 5 % solo en ventas; compras al 5 % se agrupan en `500/510/520` |
| `FORM_104_V2016_NAC_0210_PRE_5PCT` | 2016-06-01 | 2024-03-31 | Sin bloques diferenciados de 5 % |
| `LEGACY_PRE_2016` | — | 2016-05-31 | Mencionado en el manual; aún sin mapa de casilleros |

La versión se selecciona por la fecha del período fiscal, no por la fecha de la declaración. Los campos de criterio contable se confirman por declaración; nunca se rellenan con cero tácito.

## Reglas transversales

- Un casillero oficial debe tener exactamente una regla en la matriz.
- Un campo sin fuente no se muestra como cero: se marca como externo y bloquea la aprobación.
- Toda diferencia entre el valor calculado y el declarado exige motivo antes de aprobar.
- Los campos de criterio contable se resuelven con un default por empresa y revisión de excepciones, no escribiendo cada campo cada mes.
