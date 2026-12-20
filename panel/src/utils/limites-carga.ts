/**
 * Guarda de vigencia de las cargas del panel de límites.
 *
 * Cambiar de nivel o de entidad mientras una lectura sigue en vuelo es la vía
 * por la que un guardado masivo puede salir con el alcance de un nivel sobre
 * la matriz de otro. Estas reglas mantienen una sola corrida vigente: la
 * respuesta de una carga superada se descarta en lugar de instalarse, y una
 * escritura solo procede si el alcance que se está mostrando sigue siendo el
 * seleccionado.
 */

export interface AlcanceSeleccionado {
  /** Nivel plural del alcance (`bancas`, `grupos`, `agencias`, `taquillas`). */
  nivel: string;
  /** Entidad elegida, o '' cuando el alcance es el nivel completo. */
  entidad: string;
}

export interface CargaDeAlcance {
  /**
   * Pide los datos y los aplica solo si la corrida sigue siendo la vigente.
   * Devuelve `true` cuando aplicó y `false` cuando la respuesta llegó tarde,
   * cuando la carga falló o cuando otra corrida la superó.
   */
  cargar<T>(
    pedir: () => Promise<T>,
    aplicar: (datos: T) => void,
    fallar?: (error: unknown) => void,
  ): Promise<boolean>;
  /** Descarta la corrida en vuelo sin iniciar otra (cambio de selección). */
  invalidar(): void;
}

export function crearCargaDeAlcance(): CargaDeAlcance {
  let generacion = 0;

  return {
    async cargar<T>(
      pedir: () => Promise<T>,
      aplicar: (datos: T) => void,
      fallar?: (error: unknown) => void,
    ): Promise<boolean> {
      const mia = ++generacion;

      try {
        const datos = await pedir();

        if (mia !== generacion) {
          return false;
        }

        aplicar(datos);

        return true;
      } catch (error) {
        if (mia !== generacion) {
          return false;
        }

        fallar?.(error);

        return false;
      }
    },

    invalidar(): void {
      generacion++;
    },
  };
}

/** ¿El alcance que se está mostrando es el que está seleccionado ahora? */
export function alcanceCoincide(
  renderizado: AlcanceSeleccionado | null | undefined,
  actual: AlcanceSeleccionado,
): boolean {
  if (!renderizado) return false;

  return renderizado.nivel === actual.nivel && renderizado.entidad === actual.entidad;
}
