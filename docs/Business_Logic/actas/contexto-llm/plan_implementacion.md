1. El contexto del problema                                                                                               
  
  Hoy en UTAMED los docentes gestionan sus cursos día a día: crean actividades, ponen notas, pasan asistencia y arman su    
  curso. El problema aparece al final del semestre, cuando hay que cerrar el curso y pasar las notas oficiales a la Intranet
  de la universidad (Oracle / Registraduría):
  
  • UTAMED hoy no calcula la situación final reglamentaria de cada estudiante (quién se exime, quién va a examen, quién     
  reprueba por inasistencia o por nota, cuál es la nota final con examen).
  • Tampoco existe una forma ordenada y trazable de manejar el Examen final sin que contamine el promedio de presentación ni
  las ponderaciones de las evaluaciones normales.
  • Tampoco hay conexión limpia y segura para enviar el acta a la Intranet de la UTA (hoy solo existen scripts PHP antiguos 
  con bugs que mandan clases, asistencia y notas parciales), ni una forma de saber cuándo la universidad ya firmó           
  oficialmente el acta para congelar el curso y evitar que alguien siga editando notas de un curso cerrado.
  • Finalmente, si un profesor cambia una nota o un administrador actúa en su nombre para cerrar un acta, hoy no hay        
  auditoría legal suficiente que respalde quién cambió qué, cuándo y en representación de quién.

Lo que se quiere agregar 
  
En términos simples, se construye todo el motor backend (sin pantallas todavía) en tres capas: 
  
  1. Preparar el terreno, el Examen y el candado (FEAT-05.1): 
      • Crear un "Examen" especial por curso: existe desde que nace el curso, pero nace oculto y con peso 0% para no       
      molestar en los promedios. Cuando el docente lo hace visible, recién se habilita para evaluar. 
      • Ordenar la visibilidad y los grupos: no se permite crear grupos en actividades ocultas, ni ocultar actividades que
      ya tienen grupos (para evitar inconsistencias de notas fantasmas o afectar el examen no visible).
      • Relleno explícito con 1.0: no se deja enviar un acta con notas en blanco, ni tampoco se inventan 1.0s a escondidas. 
      Se crea una acción aparte para que el docente (o un Admin por él) rellene explícitamente con 1.0 lo que falte,    
      marcando que fue automático pero dejando editarlo después si el alumno entrega algo.
      • Historial y candado duro: todo cambio de nota queda registrado en bitácora, y si el curso pasa a CERRADO por firma
      externa, se bloquea cualquier escritura (notas, asistencia, mensajes, entregas, syllabus, permisos) incluso para
      SuperAdmin.
  2. Calcular pre-actas en vivo y gestionar los envíos (FEAT-05.2): 
      • Pre-acta siempre actualizada en segundo plano: cada vez que cambia una nota, asistencia o evaluación, el sistema 
      recalcula automáticamente en cola la situación de los alumnos.
      • Manejo inteligente del Examen: si un alumno ya tenía nota de examen, pero después el profe le sube una prueba y    
      queda eximido (o le baja asistencia y reprueba por inasistencia), no se borra su nota de examen; se marca como anulada
      y se ignora en el promedio. Si más tarde vuelve a necesitar examen, se reactiva sola.
      • Saber si el acta enviada quedó vieja: usando una huella digital (hash) de los resultados, el sistema sabe       
      exactamente si lo que está en UTAMED coincide con lo último que se mandó a Oracle (ENVIADO) o si cambió algo y hay que
      reenviar (DESACTUALIZADO). 
      • Control antes de enviar: al intentar enviar/reenviar, primero pregunta en vivo a Oracle si el acta ya fue firmada
      (si sí, rechaza y cierra el curso para siempre). Si sigue abierta, exige 100% de ponderaciones y cero notas faltantes,
      guarda una foto completa (snapshot v1, v2, v3...) de lo enviado y registra quién actuó. 
  3. Conectar realmente con Oracle (FEAT-05 Sub-bloques 2–4):
      • Reemplazar los 4 scripts PHP legacy por adapters limpios en Laravel para sincronizar clases y asistencia, sistema de
      evaluación y notas parciales, y finalmente crear o actualizar el acta oficial en las 5 tablas de Oracle reservando
      folio en el primer envío y actualizando el mismo registro en los reenvíos. 

