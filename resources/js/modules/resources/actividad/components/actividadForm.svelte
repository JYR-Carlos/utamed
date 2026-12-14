<script lang="ts">
  /**
   * actividadForm — Modal de creación/edición de actividades de un curso.
   *
   * Componente controlado: no hace peticiones HTTP. Valida los selects
   * obligatorios en cliente y delega en onSubmit(data); el padre
   * (pages/docente/Actividades.svelte) ejecuta el POST/PUT vía actividadApi
   * y devuelve los errores del servidor por la prop errors.
   */
  import FormModal from '@/components/custom/admin/FormModal.svelte';
  import { Checkbox } from '@/components/ui/checkbox';
  import { Label } from '@/components/ui/label';
  import type { Actividad } from '@/types/actividad';

  interface Componente {
    id_componente: number;
    /**
     * `prioridad` la calcula el modelo TipoComponente (Cátedra 1, Taller 2,
     * Laboratorio 3) y viaja serializada por $appends. Es opcional porque un
     * componente puede no tener tipo registrado.
     */
    tipo_componente?: { tipo: string; prioridad?: number } | null;
  }

  interface Unidad {
    id_unidad: number;
    nombre: string;
  }

  interface Props {
    isOpen?: boolean;
    /** Enviando; lo controla el padre porque es quien hace la petición. */
    isLoading?: boolean;
    /** Actividad a editar; null para modo creación. */
    editingActividad?: Actividad | null;
    /** Componentes del curso, opciones del select obligatorio. */
    componentes?: Componente[];
    /** Unidades del curso, opciones del select obligatorio. */
    unidades?: Unidad[];
    /** Errores de validación del servidor; la clave 'error' es mensaje global. */
    errors?: Record<string, string>;
    onClose?: () => void;
    /** Recibe el formulario ya validado en cliente. */
    /**
     * Recibe el formulario ya validado en cliente y, si se eligió, el archivo
     * del enunciado (revisión «Mi UTAmed»: se sube desde el mismo formulario).
     */
    onSubmit?: (data: Partial<Actividad>, enunciado: File | null) => void;
    /** Extensiones y tamaño máximo del enunciado; sin ellas el campo no se dibuja. */
    reglasEnunciado?: { extensiones_pdf: string[]; extensiones_img: string[]; max_mb_pdf: number; max_mb_imagen: number } | null;
  }

  let {
    isOpen = $bindable(false),
    isLoading = false,
    editingActividad = null,
    componentes = [],
    unidades = [],
    errors = {},
    onClose = () => {},
    onSubmit = () => {},
    reglasEnunciado = null,
  }: Props = $props();

  // ── Enunciado ──────────────────────────────────────────────────────────────
  let enunciado = $state<File | null>(null);
  let errorEnunciado = $state<string | null>(null);
  const aceptaEnunciado = $derived(
    reglasEnunciado ? [...reglasEnunciado.extensiones_pdf, ...reglasEnunciado.extensiones_img].map((e) => '.' + e).join(',') : '',
  );

  $effect(() => {
    if (isOpen) {
      enunciado = null;
      errorEnunciado = null;
    }
  });

  function elegirEnunciado(e: Event) {
    const input = e.currentTarget as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    errorEnunciado = null;
    if (!file || !reglasEnunciado) return (enunciado = null);
    const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
    const esPdf = reglasEnunciado.extensiones_pdf.includes(ext);
    const esImg = reglasEnunciado.extensiones_img.includes(ext);
    const maxMb = esPdf ? reglasEnunciado.max_mb_pdf : reglasEnunciado.max_mb_imagen;
    if (!esPdf && !esImg) errorEnunciado = 'El enunciado debe ser un PDF o una imagen.';
    else if (file.size > maxMb * 1048576) errorEnunciado = `El archivo supera el límite de ${maxMb} MB.`;
    else if (file.size === 0) errorEnunciado = 'El archivo está vacío.';
    enunciado = errorEnunciado ? null : file;
    if (errorEnunciado) input.value = '';
  }

  /**
   * Opciones del select, siempre en el orden Cátedra > Taller > Laboratorio.
   *
   * El backend ya las manda ordenadas; esto lo vuelve a garantizar aquí porque
   * el orden es un requisito de esta pantalla, no del emisor: el componente es
   * reutilizable y basta con que un padre nuevo arme la lista por su cuenta
   * para que el select quede en el orden de la BD sin que nadie lo note.
   *
   * Ordena por la `prioridad` que ya viene del servidor en vez de repetir aquí
   * la tabla de nombres: si mañana se agrega un tipo de componente, la
   * jerarquía se toca en un solo lugar (TipoComponente::PRIORIDAD). Los tipos
   * sin prioridad conocida caen al final, no al principio.
   */
  let componentesOrdenados = $derived(
    [...componentes].sort((a, b) => {
      const pa = a.tipo_componente?.prioridad ?? 99;
      const pb = b.tipo_componente?.prioridad ?? 99;
      return pa === pb ? a.id_componente - b.id_componente : pa - pb;
    }),
  );

  /** Errores de validación en cliente; los del servidor llegan por props.errors. */
  let clientErrors = $state<Record<string, string>>({});

  /** Campos que imprimen su propio mensaje debajo del input. */
  const CAMPOS_CON_MENSAJE = [
    'nombre',
    'tipo_actividad',
    'fecha_limite',
    'ponderacion',
    'exigencia',
    'nro_dias_adicionales_para_bloqueo',
    'id_componente',
    'id_unidad',
  ];

  /**
   * Errores del servidor que ningún campo del formulario muestra. Sin esto un
   * 422 sobre un campo no renderizado dejaba el modal abierto y mudo: el
   * docente veía que "guardar" no hacía nada y la actividad conservaba su tipo.
   */
  const erroresSinCampo = $derived(
    Object.entries(errors)
      .filter(([campo]) => campo !== 'error' && !CAMPOS_CON_MENSAJE.includes(campo))
      .map(([, mensaje]) => mensaje),
  );

  /** Estado limpio del formulario (modo creación). */
  const valoresIniciales: Partial<Actividad> = {
    nombre: '',
    fecha_limite: '',
    tipo_actividad: 'SUMATIVA',
    tipo_entrega: 'online',
    es_grupal: false,
    max_integrantes: 1,
    visible: true,
    ponderacion: 0,
    exigencia: 60,
    nro_dias_adicionales_para_bloqueo: 0,
    id_componente: 0,
    id_unidad: 0,
  };

  let formData = $state<Partial<Actividad>>({ ...valoresIniciales });
  const editandoExamen = $derived(editingActividad?.tipo_actividad === 'EXAMEN');

  // Repuebla el formulario al abrir el modal (trackea isOpen y
  // editingActividad). Aquí formData/clientErrors solo se ESCRIBEN, nunca se
  // leen, así que el efecto no se re-dispara mientras el usuario escribe.
  $effect.pre(() => {
    if (isOpen) {
      clientErrors = {};
      if (editingActividad) {
        // El input type="date" exige YYYY-MM-DD; el backend puede enviar ISO completo.
        const fecha = editingActividad.fecha_limite;
        const fechaFormato = fecha ? (typeof fecha === 'string' ? fecha.split('T')[0] : fecha) : '';

        formData = {
          ...editingActividad,
          fecha_limite: fechaFormato,
          id_unidad: editingActividad.id_unidad ?? 0,
        };
      } else {
        formData = { ...valoresIniciales };
      }
    }
  });

  /** Valida los selects obligatorios y delega el envío al padre. */
  function handleSubmit() {
    clientErrors = {};
    const errs: Record<string, string> = {};
    if (!formData.id_componente || formData.id_componente === 0) {
      errs.id_componente = 'Debe seleccionar un componente';
    }
    if (!editandoExamen && (!formData.id_unidad || formData.id_unidad === 0)) {
      errs.id_unidad = 'Debe seleccionar una unidad';
    }
    if (Object.keys(errs).length > 0) {
      clientErrors = errs;
      return;
    }
    const payload: Partial<Actividad> = editandoExamen
      ? {
          ...formData,
          tipo_actividad: 'EXAMEN',
          ponderacion: 0,
          es_grupal: false,
          max_integrantes: 1,
          id_unidad: formData.id_unidad && formData.id_unidad !== 0 ? formData.id_unidad : null,
          fecha_limite: formData.fecha_limite || null,
        }
      : formData;
    onSubmit(payload, enunciado);
  }

  /** Clases base de los campos; el color del borde lo decide cada campo según error. */
  const inputClass =
    'w-full px-3.5 py-2.5 border rounded-md text-sm text-gray-900 bg-white focus:outline-none focus:border-blue-500 focus:ring-3 focus:ring-blue-100 transition-all';
</script>

<FormModal
  bind:isOpen
  title={editingActividad ? 'Editar Actividad' : 'Nueva Actividad'}
  {onClose}
  onSubmit={handleSubmit}
  {isLoading}
>
  {#if errors.error || erroresSinCampo.length > 0}
    <div class="mb-4 rounded-md bg-red-50 border border-red-200 p-3">
      {#if errors.error}
        <p class="text-sm text-red-700">{errors.error}</p>
      {/if}
      {#each erroresSinCampo as mensaje}
        <p class="text-sm text-red-700">{mensaje}</p>
      {/each}
    </div>
  {/if}

  {#if editandoExamen}
    <div class="mb-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
      Actividad especial de <strong>Examen</strong> del curso: su ponderación es fija (0 % en el promedio parcial), es individual y permanece asociada al componente oficial que genera acta.
    </div>
  {/if}

  <div class="mb-4">
    <label for="nombre" class="block font-medium text-gray-700 mb-2 text-sm"
      >Nombre de la Actividad *</label
    >
    <input
      id="nombre"
      type="text"
      bind:value={formData.nombre}
      class="{inputClass} {errors.nombre ? 'border-red-400' : 'border-gray-300'}"
      placeholder="Ej: Tarea 1, Evaluación Parcial"
      required
    />
    {#if errors.nombre}<p class="mt-1 text-xs text-red-600">{errors.nombre}</p>{/if}
  </div>

  <div class="mb-4">
    <label for="tipo_actividad" class="block font-medium text-gray-700 mb-2 text-sm"
      >Tipo de Actividad *</label
    >
    <select
      id="tipo_actividad"
      bind:value={formData.tipo_actividad}
      disabled={editandoExamen}
      class="{inputClass} border-gray-300 disabled:bg-gray-100 disabled:text-gray-600"
      required
    >
      {#if editandoExamen}
        <option value="EXAMEN">Examen</option>
      {:else}
        <option value="SUMATIVA">Sumativa</option>
        <option value="FORMATIVA">Formativa</option>
      {/if}
    </select>
    {#if errors.tipo_actividad}<p class="mt-1 text-xs text-red-600">{errors.tipo_actividad}</p>{/if}
  </div>

  <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <div class="mb-4">
      <label for="fecha_limite" class="block font-medium text-gray-700 mb-2 text-sm"
        >Fecha Límite {editandoExamen ? '(opcional)' : '*'}</label
      >
      <input
        id="fecha_limite"
        type="date"
        bind:value={formData.fecha_limite}
        class="{inputClass} {errors.fecha_limite ? 'border-red-400' : 'border-gray-300'}"
        required={!editandoExamen}
      />
      {#if errors.fecha_limite}<p class="mt-1 text-xs text-red-600">{errors.fecha_limite}</p>{/if}
    </div>
    <!--
    <div class="mb-4">
      <label for="tipo_entrega" class="block font-medium text-gray-700 mb-2 text-sm"
        >Tipo de Entrega *</label
      >
      <select
        id="tipo_entrega"
        bind:value={formData.tipo_entrega}
        class="{inputClass} border-gray-300"
        disabled
        required
      >
        <option value="online">En línea</option>
        <option value="presencial">Presencial</option>
        <option value="hibrido">Híbrido</option>
      </select>
    </div>
    -->
  </div>

  <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <div class="mb-4">
      <label for="ponderacion" class="block font-medium text-gray-700 mb-2 text-sm">
        Ponderación (%) *
        <span class="text-muted-foreground font-normal text-xs ml-1">Debe sumar 100 en el componente</span>
      </label>
      <input
        id="ponderacion"
        type="number"
        min="0"
        max="100"
        disabled={editandoExamen}
        bind:value={formData.ponderacion}
        class="{inputClass} disabled:bg-gray-100 disabled:text-gray-600 {errors.ponderacion ? 'border-red-400' : 'border-gray-300'}"
        placeholder="Ej: 30"
        required
      />
      {#if errors.ponderacion}<p class="mt-1 text-xs text-red-600">{errors.ponderacion}</p>{/if}
    </div>

    <div class="mb-4">
      <label for="exigencia" class="block font-medium text-gray-700 mb-2 text-sm">
        Exigencia (%) *
        <span class="text-muted-foreground font-normal text-xs ml-1">Umbral de aprobación</span>
      </label>
      <input
        id="exigencia"
        type="number"
        min="0"
        max="100"
        bind:value={formData.exigencia}
        class="{inputClass} {errors.exigencia ? 'border-red-400' : 'border-gray-300'}"
        placeholder="Ej: 60"
        required
      />
      {#if errors.exigencia}<p class="mt-1 text-xs text-red-600">{errors.exigencia}</p>{/if}
    </div>
  </div>

  <div class="mb-4">
    <label for="nro_dias_adicionales_para_bloqueo" class="block font-medium text-gray-700 mb-2 text-sm">
      Días de holgura
      <span class="text-muted-foreground font-normal text-xs ml-1">Días adicionales después de la fecha límite para bloquear entregas</span>
    </label>
    <input
      id="nro_dias_adicionales_para_bloqueo"
      type="number"
      min="0"
      bind:value={formData.nro_dias_adicionales_para_bloqueo}
      class="{inputClass} {errors.nro_dias_adicionales_para_bloqueo ? 'border-red-400' : 'border-gray-300'}"
      placeholder="0"
    />
    {#if errors.nro_dias_adicionales_para_bloqueo}<p class="mt-1 text-xs text-red-600">{errors.nro_dias_adicionales_para_bloqueo}</p>{/if}
  </div>

  <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <div class="mb-4">
      <label for="id_componente" class="block font-medium text-gray-700 mb-2 text-sm"
        >Componente *</label
      >
      <select
        id="id_componente"
        bind:value={formData.id_componente}
        disabled={editandoExamen}
        class="{inputClass} disabled:bg-gray-100 disabled:text-gray-600 {errors.id_componente || clientErrors.id_componente
          ? 'border-red-400'
          : 'border-gray-300'}"
        required
      >
        <option value={0}>Seleccione un componente</option>
        {#each componentesOrdenados as comp}
          <option value={comp.id_componente}>
            {comp.tipo_componente?.tipo ?? `Componente ${comp.id_componente}`}
          </option>
        {/each}
      </select>
      {#if componentes.length === 0}
        <p class="mt-1 text-xs text-amber-600">Este curso no tiene componentes registrados.</p>
      {:else if errors.id_componente || clientErrors.id_componente}
        <p class="mt-1 text-xs text-red-600">
          {errors.id_componente ?? clientErrors.id_componente}
        </p>
      {/if}
    </div>

    <div class="mb-4">
      <label for="id_unidad" class="block font-medium text-gray-700 mb-2 text-sm">
        Unidad {editandoExamen ? '(no aplica)' : '*'}
      </label>
      <select
        id="id_unidad"
        bind:value={formData.id_unidad}
        disabled={editandoExamen}
        class="{inputClass} disabled:bg-gray-100 disabled:text-gray-600 {errors.id_unidad || clientErrors.id_unidad
          ? 'border-red-400'
          : 'border-gray-300'}"
        required={!editandoExamen}
      >
        <option value={0}>{editandoExamen ? 'Sin unidad (todo el curso)' : 'Seleccione una unidad'}</option>
        {#each unidades as unidad}
          <option value={unidad.id_unidad}>
            {unidad.nombre}
          </option>
        {/each}
      </select>
      {#if unidades.length === 0}
        <p class="mt-1 text-xs text-amber-600">Este curso no tiene unidades registradas.</p>
      {:else if errors.id_unidad || clientErrors.id_unidad}
        <p class="mt-1 text-xs text-red-600">{errors.id_unidad ?? clientErrors.id_unidad}</p>
      {/if}
    </div>
  </div>

  <div class="mb-4 flex items-center gap-2">
    <Checkbox
      id="es_grupal"
      disabled={editandoExamen}
      checked={Boolean(formData.es_grupal)}
      onCheckedChange={(v) => {
        // Grupal exige al menos 2 integrantes; volver a individual fuerza 1.
        formData.es_grupal = v;
        if (v && (formData.max_integrantes ?? 1) < 2) {
          formData.max_integrantes = 2;
        } else if (!v) {
          formData.max_integrantes = 1;
        }
      }}
    />
    <Label for="es_grupal" class="text-sm text-gray-700 cursor-pointer font-normal">
      Es una actividad grupal
    </Label>
  </div>

  {#if formData.es_grupal}
    <div class="mb-4">
      <label for="max_integrantes" class="block font-medium text-gray-700 mb-2 text-sm"
        >Máximo de Integrantes</label
      >
      <input
        id="max_integrantes"
        type="number"
        min="2"
        max="10"
        bind:value={formData.max_integrantes}
        class="{inputClass} border-gray-300"
      />
    </div>
  {/if}

  <div class="mb-4 flex items-center gap-2">
    <Checkbox
      id="visible"
      checked={Boolean(formData.visible)}
      onCheckedChange={(v) => {
        formData.visible = v;
      }}
    />
    <Label for="visible" class="text-sm text-gray-700 cursor-pointer font-normal">
      Visible para estudiantes
    </Label>
  </div>

  {#if reglasEnunciado}
    <div class="mb-1">
      <label for="enunciado" class="block font-medium text-gray-700 mb-2 text-sm">Enunciado</label>
      {#if editingActividad?.archivo_enunciado && !enunciado}
        <p class="mb-2 text-sm text-gray-700">
          Actual: <span class="font-semibold">{editingActividad.archivo_enunciado.nombre_original}</span>. Elige otro archivo para reemplazarlo.
        </p>
      {/if}
      <input
        id="enunciado"
        type="file"
        accept={aceptaEnunciado}
        onchange={elegirEnunciado}
        class="{inputClass} border-dashed border-gray-300 file:mr-3 file:rounded file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-sm file:font-semibold"
      />
      <p class="mt-1 text-xs text-gray-600">
        PDF hasta {reglasEnunciado.max_mb_pdf} MB o imagen hasta {reglasEnunciado.max_mb_imagen} MB. Se sube al guardar la actividad.
      </p>
      {#if errorEnunciado}<p class="mt-1 text-xs text-red-600">{errorEnunciado}</p>{/if}
    </div>
  {/if}
</FormModal>
