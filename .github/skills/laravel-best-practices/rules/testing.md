# Testing

Reglas de pruebas con Pest. Fuente de verdad: `docs/04-testing-strategy.md`, `docs/07-governance-and-best-practices.md` y `docs/ai/02-git-and-pr-workflow.md`.

## Reglas

- Usar Pest; `LazilyRefreshDatabase` sobre `RefreshDatabase` para mayor velocidad.
- `assertModelExists()` sobre `assertDatabaseHas()` crudo.
- Usar estados y secuencias de factories sobre sobrescrituras manuales.
- Fakes (`Event::fake()`, `Exceptions::fake()`, `Http::fake()`) siempre **después** del setup de factories, no antes.
- Usar `recycle()` para compartir instancias de relación entre factories.
- Cada endpoint nuevo requiere prueba de aislamiento de tenant (tenant A no lee tenant B).
- Sin `sleep()`, llamadas de red reales ni credenciales reales en tests.
- Cobertura mínima 80% en el módulo tocado.
- Ejecutar en Docker: `docker compose exec -T app ./vendor/bin/pest` (o `make check`).
