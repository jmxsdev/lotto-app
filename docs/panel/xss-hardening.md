# Hardening de XSS en el panel

El panel construye tablas, chips y opciones con `innerHTML` y valores que vienen
de la API. Ese patrón es sistémico y preexistente; no lo introdujo la Fase 2.

## Estado actual

- `panel/src/pages/masters.astro` ya escapa `nombre`, `email` y `banca.name`
  con `escapeHtml` en el render nuevo.
- `panel/src/pages/bancas/detalle.astro` construye las opciones del select con
  `document.createElement` + `textContent`, no con `innerHTML`.
- El resto del panel sigue interpolando nombres, emails, códigos y mensajes en
  `innerHTML`. Un valor con `<`, `>` o comillas puede romper el HTML o ejecutar
  script.

## Plan

1. Usar `escapeHtml` (`panel/src/utils/html.ts`) en toda interpolación de
   valores no confiables.
2. Migrar los renders nuevos a `textContent`/DOM cuando sea posible.
3. Agregar tests de render con payloads como `<img src=x onerror=alert(1)>`,
   `"` y `'`.
4. Prioridad: Fase 6 (hardening) o un slice dedicado de seguridad del panel.
