# Análisis y División de Implementación — `FEAT-05.2` (Segunda Fase de Pre-Actas)

> **Tarjeta Trello:** [`#224 · FEAT-05.2`](https://trello.com/c/PpTcKJQi) (`5 pts` Fibonacci · P2 · Release R2)  
> **Rama de trabajo:** `feat/cierre-curso-preactas`  
> **Depende de:** [`#223 · FEAT-05.1`](https://trello.com/c/SuESgPyd) *(ya implementada en esta rama)*  
> **Plan maestro:** `docs/Business_Logic/actas/implementation_plan_cierre_curso_preactas.md`  
> **Alcance:** Backend + Eventos/Cola (`ShouldQueueAfterCommit`) + Verificación Oracle `REG_CAB_ACTA` + Orquestación de Envíos/Snapshots *(sin UI en esta etapa)*.

---

## 1. Base ya disponible desde `FEAT-05.1`

- **Base de datos (`26_add_examen_to_actividad.php`, `27_add_actas_auditoria_y_preactas.php`):** columnas de pre-acta en `curso.inscripcion_curso`, `nota_cierre_automatica` en `agenda.integrante_grupo`, y tablas `curso.acta`, `curso.acta_envio`, `curso.acta_evento_log` y `agenda.historial_nota`.
- **Modelos y Enums:** `Acta`, `ActaEnvio`, `ActaEventoLog`, `InscripcionCurso`, `EstadoActa`, `EstadoCurso`, `SituacionActa`, `OrigenHistorialNota`, `TipoActividad::EXAMEN`.
- **Servicios y candado:** `ExamenActividadService`, helpers en `Curso` (`titularesFirmantesIds()`, `esEjecutadoPorAdmin()`, `registrarEventoActa()`, `registrarCambioNota()`, `rellenarNotasFaltantesConMinima()`), middleware `EnsureCursoAbierto` y trait `BloqueablePorCursoCerrado`.

---

## 2. Los 4 Pilares de `FEAT-05.2`

1. **Pilar 1 — Motor de Cálculo Reglamentario (`CalculoActaCursoService`):**
   - Calcula para cada alumno `INSCRITO` sobre sumativas `visible = true`, asistencia por componente y actividad `EXAMEN` (sin inventar `1.0`s en vivo).
   - Redondeo doble paso Art. 25 (`round(round($x, 2, PHP_ROUND_HALF_UP), 1, PHP_ROUND_HALF_UP)`).
   - Precedencia estricta: `INCOMPLETO` → `PP` / Regla del Rojo / `NP` (`min(PP, 3.9)`) → `REPROBADO_INASISTENCIA` (fallback `0%` Cátedra / `70%` Taller y Laboratorio) → `REPROBADO_NOTA` (`NP < 3.2`) → `EXIMIDO` (`!tiene_rojo_sumativo && NP >= 4.0`) → `A_EXAMEN` / `REPROBADO_EXAMEN` (`EX < 4.2`, `0.8*NP + 0.2*EX`) / `APROBADO_EXAMEN` (`EX >= 4.2`, `0.8*PP + 0.2*EX`).
   - Invalidación y rehabilitación no destructiva del examen (`examen_anulado`, `motivo_anulacion_examen`, eventos `EXAMEN_ANULADO` / `EXAMEN_REHABILITADO`).
2. **Pilar 2 — Detección de Cambios por Huella Digital (`ActaDigestBuilder`):**
   - Calcula un `SHA-256` determinístico del estado efectivo de los inscritos ordenados por `id_estudiante`.
   - Gestiona la transición `NO_ENVIADO` → `PREACTA_CALCULADA` y, tras un envío previo, `ENVIADO` ↔ `DESACTUALIZADO` (si se revierte una nota al valor ya enviado, vuelve automáticamente a `ENVIADO`).
3. **Pilar 3 — Pipeline Reactivo Event-Based (`Events` + `RecalcularPreActaCursoListener`):**
   - Auditoría síncrona en el request vs. recálculo asíncrono en cola `database` (`ShouldQueueAfterCommit`).
   - Control de ráfagas con `ShouldBeUniqueUntilProcessing` (`preacta-curso-{$idCurso}`) + aislamiento con `lockForUpdate()`.
   - Eventos: `NotaCursoModificada`, `NotasMinimasRellenadas`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`, `PreActaRecalculada`, `ActaFirmaExternaDetectada`.
4. **Pilar 4 — Verificación Externa Oracle y Orquestación de Envío (`OracleActaStatusService` + `ActaEnvioService`):**
   - **4A (`ActaExternaStatusChecker` + `OracleActaStatusService`):** consulta en vivo `REGISTRADURIA.REG_CAB_ACTA` (`CBA_FECHA_CIERRE IS NOT NULL` + hook para Registraduría). Al detectar firma oficial, transiciona atómicamente el curso a `FIRMADO_INTRANET` + `CERRADO` y despacha `ActaFirmaExternaDetectada`.
   - **4B (`ActaExternaWriter` + `ActaEnvioService`):** verifica estado externo en vivo, recalcula síncronamente, exige sumativas visibles = `100%` y `0` notas faltantes (incluyendo `A_EXAMEN`), invoca el contrato desacoplado de escritura Oracle (v1 crea `CBA_ID`, v2+ actualiza el mismo), guarda snapshot versionado en `curso.acta_envio` y trazabilidad de representación Admin (`titulares_firmantes_ids`, `id_usuario_actor`, `enviado_por_admin`).

---

## 3. Mapa de Dependencias entre Pilares

```mermaid
flowchart TD
    F51["Base existente (FEAT-05.1)<br/>BD, Modelos, Enums, Candado"] --> P2["Pilar 2: ActaDigestBuilder<br/>(SHA-256 puro)"]
    P2 --> P1["Pilar 1: CalculoActaCursoService<br/>(Cálculo + Anulación Examen)"]
    F51 --> P4A["Pilar 4A: Verificación Oracle<br/>(ActaExternaStatusChecker +<br/>OracleActaStatusService)"]

    P1 --> P3["Pilar 3: Pipeline Reactivo<br/>(Eventos + Listener Queued +<br/>Cableado en Controladores)"]

    P1 --> P4B["Pilar 4B: Orquestación de Envío<br/>(ActaExternaWriter +<br/>ActaEnvioService)"]
    P4A --> P4B
```

### Independencia real
- **Pilar 2 (`ActaDigestBuilder`)** es completamente independiente: solo toma filas normalizadas de alumnos y devuelve un SHA-256.
- **Pilar 1 (`CalculoActaCursoService`)** depende únicamente de **Pilar 2** (para actualizar `hash_preacta_actual` y decidir `ENVIADO` ↔ `DESACTUALIZADO`). No necesita colas ni Oracle para funcionar y testearse al 100%.
- **Pilar 4A (`OracleActaStatusService`)** es **100% independiente de Pilares 1, 2 y 3**: solo lee `curso.acta` / `curso.componente`, consulta `REG_CAB_ACTA` en Oracle y, si detecta cierre oficial, transiciona el curso a `FIRMADO_INTRANET` + `CERRADO`.
- **Pilar 3 (Eventos y Cola)** depende solo de **Pilar 1** (el listener llama a `CalculoActaCursoService`). No depende de Oracle ni del servicio de envío.
- **Pilar 4B (`ActaEnvioService`)** es el **punto de convergencia**: une **Pilar 4A** (verifica en vivo en Oracle antes de emitir) + **Pilar 1/2** (recalcula síncronamente y congela el hash/snapshot). No depende de Pilar 3.

---

## 4. División Propuesta para el Plan de Implementación

| Fase / Sub-bloque | Qué incluye | Depende de | Se puede hacer en paralelo con |
| :--- | :--- | :--- | :--- |
| **Fase A — Núcleo de cálculo y hash** *(Pilares 1 + 2)* | `ActaDigestBuilder` + `CalculoActaCursoService` + tests unitarios (`CalculoActaCursoTest`: redondeo Art. 25, rojos, inasistencia, `< 3.2`, examen 80/20, anulación/rehabilitación, SHA-256). | Solo `FEAT-05.1` | **Fase B** |
| **Fase B — Verificación externa Oracle** *(Pilar 4A)* | Contrato `ActaExternaStatusChecker` + `OracleActaStatusService` + evento `ActaFirmaExternaDetectada` + tests de detección de firma y cierre atómico `423`. | Solo `FEAT-05.1` | **Fase A** y **Fase C** |
| **Fase C — Reactividad en cola y disparadores** *(Pilar 3)* | Eventos (`NotaCursoModificada`, `NotasMinimasRellenadas`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`, `PreActaRecalculada`) + `RecalcularPreActaCursoListener` (`ShouldQueueAfterCommit` + `ShouldBeUniqueUntilProcessing`) + cableado en controladores y `Curso.php` + tests de cola/coalescing. | **Fase A** | **Fase B** y **Fase D** |
| **Fase D — Orquestación de envío y snapshots** *(Pilar 4B)* | Contrato `ActaExternaWriter` + `ActaEnvioService` (validación `100%` y `0` faltantes, v1/v2+ sobre mismo `CBA_ID`, snapshots `curso.acta_envio`, representación Admin) + `CierreExternoYActasTest` completo. | **Fase A** + **Fase B** | **Fase C** |

### Estrategias de ejecución
1. **1 persona (orden lineal óptimo):** `Fase A → Fase C → Fase B → Fase D` *(deja primero toda la pre-acta local reactiva funcionando de punta a punta y luego agrega Oracle + envío versionado).*
2. **2 personas en paralelo:**
   - **Persona 1:** `Fase A → Fase C` *(motor de cálculo, hash, eventos, cola y cableado en controladores).*
   - **Persona 2:** `Fase B → Fase D` *(arranca inmediatamente con verificación Oracle en Fase B y, al estar Fase A lista, implementa `ActaEnvioService` en Fase D).*

---

## 5. Puntos Finos a Considerar antes de Implementar

1. **Cruce `SeccionIXContenido` ↔ `curso.componente`:** `ComponenteEvaluacion` identifica componentes por nombre string (`$componente`) y `tipo_componente` usa `tipo`; normalizar tildes/mayúsculas y definir fallback normalizado cuando falte `Programa` o pesos completos.
2. **Asistencia (fallback y clases sin registros):** respetar fallback diferenciado (`0%` Cátedra, `70%` Taller/Laboratorio cuando `porcentaje_asistencia_obligatoria` es `null`), evitar división por cero cuando un componente tenga `0` clases y confirmar el criterio para clases sin fila en `curso.asistencia`.
3. **Contrato `ActaExternaWriter`:** mantener desacoplada la escritura en las 5 tablas Oracle (Sub-bloques 2–4 de `FEAT-05`) para testear todo el ciclo v1/v2+ con fakes/mocks.
4. **Disparadores en controladores:** cablear eventos en `DocenteActivityController`, `Curso::rellenarNotasFaltantesConMinima()`, `AsistenciaController`, `Admin\ComponenteController` (incluyendo `toggleGeneraActa`) y `Admin\InscripcionCursoController` (`store`, `storeBulk`, `updateEstado`, `destroy`, `inscripcionAutomatica`, `sincronizarInscripciones`). Evaluar también si cambios en Sección IX de `ProgramaController` deben despachar `EstructuraEvaluativaModificada`.
5. **Validación `100%` de sumativas:** usar tolerancia de punto flotante (`abs($suma - 100.0) < 0.01`) en `ActaEnvioService`.
