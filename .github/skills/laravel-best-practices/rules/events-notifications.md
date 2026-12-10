# Eventos y notificaciones

Reglas para eventos, notificaciones y mensajería. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§2.2).

## Reglas

- Usar discovery de eventos sobre registro manual; ejecutar `event:cache` en producción.
- Usar `ShouldDispatchAfterCommit` / `afterCommit()` dentro de transacciones de base de datos.
- Encolar notificaciones y mailables con `ShouldQueue`.
- Usar notificaciones on-demand para destinatarios que no son usuarios.
- Usar `HasLocalePreference` en modelos notificables.
- Usar `assertQueued()` no `assertSent()` para mailables en cola.
