Las líneas nuevas en .env.example:43-53 son ajustes opcionales (por eso vienen comentados con #) para que UTAMED pueda consultar en otro sistema de la universidad (una base de datos Oracle de Intranet) si el acta oficial de notas de un curso ya fue firmada o enviada a Registraduría y, en ese caso, bloquear el curso en UTAMED para que nadie más modifique notas.  
  
Divididos por grupo, sirven para esto:
  
1. Protección si el sistema externo se cae o está lento
      • ORACLE_DB_TIMEOUT=10: le dice a UTAMED que espere como máximo 10 segundos al consultar Oracle. Si no responde a     
      tiempo, aborta de forma segura en vez de dejar la página colgada.
2. Dónde buscar el acta en Oracle
      • ORACLE_ACTAS_CONNECTION=oracle: indica qué conexión de base de datos usar (por defecto, la conexión oracle ya       
      configurada arriba).
      • ORACLE_ACTAS_TABLA_CABECERA=REGISTRADURIA.REG_CAB_ACTA: indica el nombre exacto de la tabla en Oracle donde están   
      las cabeceras de actas. Sirve por si en pruebas o en el futuro el esquema/tabla se llama distinto.
3. Regla extra: detectar si el acta fue "Enviada a Registraduría"
      • Hoy (09/12/2026) todavía no está confirmado en qué columna o tabla de Oracle queda marcado ese envío, así que esta parte viene   
      apagada por defecto (ORACLE_ACTAS_REGISTRADURIA_ENABLED=false).
      • Cuando el equipo de TI confirme dónde se guarda ese dato, se enciende (true) sin tener que reprogramar la aplicación,
      eligiendo una de dos formas (ORACLE_ACTAS_REGISTRADURIA_STRATEGY):
          • column (el dato está en la misma tabla de cabeceras): se indica el nombre de la columna de fecha (...           
          COLUMN_FECHA) o de estado/marca (...COLUMN_FLAG) y qué valores significan "enviada" (...FLAG_VALUES, por ejemplo  
          S,1,E,ENVIADA).
          • table (el dato está en otra tabla aparte): se indica el nombre de esa tabla (...TABLE), qué columna la relaciona
          con el acta (...FK_COLUMN, por defecto CBA_ID) y qué columna trae la fecha de envío (...TABLE_FECHA_COLUMN).

  
