*El modelo de negocio (cómo funciona el mundo real)*
  
El diseño actual parte de una idea central: UTAMED es el cuaderno de trabajo vivo del docente, mientras que la Intranet de
la UTA (Oracle) es el registro oficial.
  
**1. Libertad total mientras no exista firma oficial:**
En la vida real los profesores corrigen pruebas atrasadas, revisan reclamos de notas, ajustan asistencias o toman exámenes en fechas flexibles. Por eso no se ponen candados internos artificiales ("cierre de notas" previo al examen). El curso está simplemente abierto hasta que el acta se firme oficialmente en Intranet.
  1. Reglas académicas para llegar a la nota final:
      • Cada curso puede tener de 1 a 3 distintos componentes (cátedra, taller y laboratorio), cada uno con su peso y su exigencia mínima de asistencia (por defecto 0% para catedra y 70% para taller y laboratorio). Uno de esos componentes es el oficial que genera el acta en la UTA, el cual es el primero que haya en el orden establecido (c > t > l).
      • Con las evaluaciones sumativas visibles se saca el Promedio Parcial (PP). 
      • Regla del rojo: si el alumno tiene aunque sea una sumativa con nota roja (< 4.0), su Nota de Presentación (NP) queda topeada en 3.9 aunque su promedio aritmético sea mayor.
      • Asistencia manda primero: si tiene menos asistencia de la mínima establecida en cualquier componente, reprueba por inasistencia (PF = min(PP, 3.9)), sin derecho a examen.
      • Nota mínima para examen: si su presentación es menor a 3.2, reprueba directo porque con un examen que vale 20% es matemáticamente imposible llegar a 4.0. 
      • Eximición: si cumple asistencia, no tiene rojos y tiene >= 4.0, queda eximido y su nota final es su nota de presentación. 
      • Examen (80% presentación / 20% examen): el que no se eximió pero sí tiene derecho a examen rinde el examen. Si saca < 4.2 en el examen, pondera contra su NP (castigada si tenía rojos) y reprueba; si saca >= 4.2, pondera contra su Promedio Parcial real y aprueba.
  2. Relación con la Intranet (Oracle) y Registraduría:
      • Cada curso tiene una única acta en Intranet.
      • El docente puede enviarla "en borrador oficial" (abierta, sin fecha de cierre) y reenviarla las veces que necesite si luego corrigió una nota o asistencia; cada envío y reenvío sobreescribe esa misma acta en Oracle.
      • En algún momento, fuera de UTAMED, el acta se firma oficialmente en Intranet (y pasa a Registraduría). En ese instante el curso se considera definitivamente cerrado y nadie —ni siquiera un SuperAdmin— puede volver a tocar nada de ese curso (solo leerlo o usarlo como plantilla limpia para copiarlo a otro semestre).
      • A veces el docente titular no puede hacer el trámite y un Administrador rellena notas faltantes o envía el acta por él: legalmente ante la UTA el responsable sigue siendo el docente titular, pero internamente UTAMED debe dejar constancia de que el botón lo apretó un Admin en su representación.
      • **Autorización sobre notas del acta y emisión (`EXAMEN`, relleno `1.0` y envío):** sólo el docente pone notas que van al acta (o un Admin global en representación del titular). Aunque un ayudante tenga permisos delegados (`actividades:evaluar` o `cursos:editar`), no puede calificar el `EXAMEN` ni ejecutar el relleno con `1.0` ni enviar el acta: en backend recibe `403` (`AutorizaSobreActividad::puedeCalificarExamen()` en calificación manual y `ActaPolicy::puedeFirmarOAlterarActa()` exigiendo `titularesFirmantesIds()` o `esAdministradorGlobal()` en `rellenarMinimas`/`enviar`), y la UI oculta esas acciones según `permisos` evaluados desde `ActaPolicy`.

**2. Alcance actual y extensibilidad a otras carreras (Trabajo futuro):**
  • Las reglas descritas arriba (1 único componente oficial `genera_acta = true` en orden `C > T > L`, 1 examen obligatorio por componente que genera acta, ponderación fija `80% / 20%`, regla del rojo con tope `3.9` y corte `< 3.2`) corresponden al reglamento vigente de la carrera actual.
  • El diseño de base de datos y servicios se mantiene desacoplado por componente (`genera_acta`) y con parámetros centralizados para soportar en el futuro otras carreras con reglas distintas (asignaturas sin examen obligatorio, múltiples componentes que generen actas independientes, otras ponderaciones de examen o exigencias diferenciadas de asistencia).
