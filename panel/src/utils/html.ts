const HTML_ENTITIES: Record<string, string> = {
  '&': '&amp;',
  '<': '&lt;',
  '>': '&gt;',
  '"': '&quot;',
  "'": '&#39;',
};

/**
 * Escapa un valor antes de interpolarlo en HTML.
 *
 * El panel todavía construye tablas con innerHTML; usar este helper en los
 * valores que vienen de la API evita XSS reflejado en los nuevos renders.
 */
export function escapeHtml(value: unknown): string {
  return String(value ?? '').replace(/[&<>"']/g, (char) => HTML_ENTITIES[char] ?? char);
}
