# Blade y vistas

Reglas para plantillas Blade. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§4).

## Reglas

- El frontend principal de Autotributo es **Vue 3**; usar Blade solo cuando el proyecto lo tenga establecido.
- Usar componentes de Blade sobre `@include`.
- Usar `@pushOnce` para scripts por componente.
- `$attributes->merge()` en plantillas de componentes.
- View Composers para datos de vista compartidos.
- Nunca lógica de negocio ni consultas en plantillas Blade.
