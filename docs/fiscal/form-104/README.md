# Formulario 104 · documentación contable

Documentación de referencia para la construcción automática del Formulario 104 (IVA). No reemplaza al formulario oficial del SRI ni constituye una firma contable.

## Archivos

| Archivo | Rol | Autoridad |
| :-- | :-- | :-- |
| `manual-contable-104-referencia.md` | Manual técnico contable aportado por el contador. Describe la lógica de negocio, los perfiles de contribuyente y los escenarios numéricos. | Referencia. Usa la numeración anterior a 2024; no se transcribe literal. |
| `errata-contador-104.md` / `.pdf` | Ocho correcciones de numeración contra el formulario vigente, listas para revisión del contador. | Vinculante una vez confirmada. |
| `matriz-reglas-104.md` | Una fila por casillero con origen (XML, fórmula, criterio, externo, no aplica), dependencias, default y firma. | Contrato de cálculo para el motor y la UI. |

## Precedencia

1. Formulario oficial vigente del SRI (Resolución NAC-DGERCGC16-00000210 y guía de llenado).
2. `errata-contador-104.md` (correcciones acordadas).
3. `matriz-reglas-104.md` (implementación).
4. `manual-contable-104-referencia.md` (contexto y criterio contable).

## Reglas transversales

- Un casillero oficial debe tener exactamente una regla en la matriz.
- Un campo sin fuente no se muestra como cero: se marca como externo y bloquea la aprobación.
- Toda diferencia entre el valor calculado y el declarado exige motivo antes de aprobar.
- Los campos de criterio contable se resuelven con un default por empresa y revisión de excepciones, no escribiendo cada campo cada mes.
