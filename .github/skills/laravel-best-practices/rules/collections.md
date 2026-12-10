# Colecciones

Reglas para operaciones sobre colecciones de Laravel. Fuente de verdad: `docs/07-governance-and-best-practices.md`.

## Reglas

- Usar mensajes de orden superior para operaciones simples de colección.
- Elegir `cursor()` vs. `lazy()` según las necesidades de la relación.
- Usar `lazyById()` al actualizar registros mientras se itera.
- Usar `toQuery()` para operaciones bulk sobre colecciones.
