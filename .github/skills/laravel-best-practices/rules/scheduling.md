# Programación de tareas

Reglas para el programador de tareas de Laravel. Fuente de verdad: `docs/07-governance-and-best-practices.md`.

## Reglas

- `withoutOverlapping()` en tareas de duración variable.
- `onOneServer()` en despliegues multi-servidor.
- `runInBackground()` para tareas largas concurrentes.
- `environments()` para restringir tareas a entornos adecuados.
- `takeUntilTimeout()` para procesamiento acotado en el tiempo.
- Usar grupos de schedule para configuración compartida.
