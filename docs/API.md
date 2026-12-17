# API de ChiTito

Mismo origen que Vue; consultas públicas de solo lectura.
Todas las fechas JSON están en UTC. Vue muestra fechas en `America/Tijuana`.

| Método | Ruta | Función |
|---|---|---|
| GET | `/api/device` | Identidad, estado, última comunicación, última lectura y salud del consumidor |
| GET | `/api/telemetry/latest` | Última medición o `data: null` |
| GET | `/api/telemetry/history` | Historial original paginado |
| GET | `/api/telemetry/chart` | Promedios por intervalo, aproximadamente hasta 241 puntos |
| GET | `/up` | Salud HTTP de Laravel, sin datos privados |

Las consultas de telemetría admiten 100 solicitudes por minuto por IP.

Historial y gráficas aceptan `from` y `to` en formato
`2026-10-12T10:00:00+00:00` (codificar `+` como `%2B` en URLs). Rango máximo 366 días;
por omisión, últimas 24 horas. El historial admite `page` (1–10000) y `per_page`
(1–100, predeterminado 25). Orden: fecha descendente e ID descendente.

Las respuestas habituales usan `{"data": ...}`. La paginación incluye `data`,
`current_page`, `last_page`, `total` y enlaces. Las gráficas incluyen
`meta.bucket_seconds`, `meta.aggregation = mean` y `meta.timezone = UTC`.
Errores Laravel JSON: `message`, y `errors` en validación; estados 422 y
429 según corresponda.

Los promedios de peso siguen siendo unidades crudas; no se convierten a gramos.
Los valores nulos no se sustituyen por cero. La caché de gráficas dura 15 segundos
y mantiene una sola entrada por dispositivo. El navegador consulta el
dispositivo cada 3 segundos sin peticiones solapadas y el historial/gráficas cada
cinco ciclos, aproximadamente 15 segundos.

Con firmware v2, latest e history incluyen gramos, agua_pct, ppm y sensores (estados, claridad, tramo y evento de mascota). El dispositivo incluye mascota e identificada_at. Las gráficas agregan gramos, ppm, agua_pct y nivel_calibrado, que excluye las filas antiguas. Ver [sensores](SENSORES.md).

## Control v3

GET y POST /api/operations requieren credencial de operador. POST recibe type y params y devuelve id; el estado final proviene de result. La telemetría v3 publica agua como unknown, low o enough, sin porcentajes, y expone los estados modo, habilitado, estable, progreso y tds_estado. Las columnas antiguas se conservan. Consulta [instalación](SENSORES.md).

GET /api/calibration muestra ajustes recientes y si la ventana de calibración completa está abierta. POST /api/calibration admite la tara y, hasta CHITITO_CALIBRATION_UNTIL (fecha Unix en segundos), peso conocido, referencias de tolva y TDS. Requiere telemetría reciente y actuadores deshabilitados. Los resultados se guardan en operations. Las órdenes de dispensado permanecen protegidas en /api/operations.
