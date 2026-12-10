# Configuración

Reglas para variables de entorno y configuración. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§3.1).

## Reglas

- Llamar a `env()` **solo dentro de archivos de `config/`**; nunca en modelos, acciones, controladores ni jobs.
- Usar `App::environment()` o `app()->isProduction()` para comprobar el entorno.
- Preferir archivos de configuración, archivos de idioma y constantes sobre texto hardcodeado.
- No llamar a `config()` dentro de bucles.
- No commitear `.env`; usar `config()` para secretos y cifrar credenciales sensibles (ver `rules/fiscal-sri.md`).
