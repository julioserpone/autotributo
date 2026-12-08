# Formulario 104 · documentación contable

Documentación de referencia para la construcción automática del Formulario 104 (IVA). No reemplaza al formulario oficial del SRI ni constituye una firma contable.

## Archivos

| Archivo | Rol | Autoridad |
| :-- | :-- | :-- |
| `especificacion-tecnica-104-v3.md` | **Especificación vigente.** Manual actualizado que cierra la fórmula del 615, el signo de 608/610-614 y la inclusión del 560 en el 564. Mantiene la lógica contable y los campos editables. | Referencia principal para fórmulas y criterio contable. |
| `manual-contable-104-referencia-v2.md` | Manual con el **esqueleto versionado** (`V2025_02`, `V2024_04`, `V2016`), ruteo XML, grafo de fórmulas y campos editables. La v3 no repite ese JSON. | Referencia para el motor versionado. |
| `manual-contable-104-referencia.md` | Versión 1 del manual, conservada solo para trazabilidad. Usa la numeración anterior y no debe transcribirse. | Histórica. No usar. |
| `errata-contador-104.md` / `.pdf` | Estado de las ocho correcciones de numeración y de los cinco puntos abiertos, actualizado contra la v3. | Vinculante una vez confirmada. |
| `matriz-reglas-104.md` | Una fila por casillero con origen (XML, fórmula, criterio, externo, no aplica), dependencias, default y firma. Incluye la selección de versión por período y las vigencias de tarifas. | Contrato de cálculo para el motor y la UI. |

## Precedencia

1. Formulario oficial vigente del SRI (Resolución NAC-DGERCGC16-00000210 y guía de llenado).
2. `errata-contador-104.md` (correcciones acordadas y puntos abiertos).
3. `matriz-reglas-104.md` (implementación).
4. `especificacion-tecnica-104-v3.md` (fórmulas y criterio contable actualizados).
5. `manual-contable-104-referencia-v2.md` (esqueleto versionado y ruteo XML).
6. `manual-contable-104-referencia.md` (solo histórica).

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
