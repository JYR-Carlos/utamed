<script lang="ts">
  import axios from "axios";
  import type { BibliografiaSyllabus } from "@/types/syllabus.types";
  import { nombreUnidad } from "@/utils/formatters";

  interface Props {
    isOpen?: boolean;
    unidades?: any[];
    idCurso?: number | null;
    idPrograma?: number | null;
    submitting?: boolean;
    serverError?: string | null;
    closeOnSave?: boolean;
    onClose: () => void;
    onSave: (data: BibliografiaSyllabus) => void;
  }

  let {
    isOpen = false,
    unidades = [],
    idCurso = null,
    idPrograma = null,
    submitting = false,
    serverError = null,
    closeOnSave = true,
    onClose,
    onSave,
  }: Props = $props();

  let isUploading = $state(false);
  let uploadError = $state("");
  let validationError = $state("");
  let uploadedFileName = $state("");
  let uploadType = $state<"url" | "file">("url");

  let formData = $state<BibliografiaSyllabus>({
    titulo: "",
    autor: "",
    cita: "",
    editorial: "",
    anio: new Date().getFullYear(),
    es_bibliografia_uta: false,
    url: "",
    uuid_archivo: null,
    id_unidad: null,
  });

  function resetForm() {
    formData = {
      titulo: "",
      autor: "",
      cita: "",
      editorial: "",
      anio: new Date().getFullYear(),
      es_bibliografia_uta: false,
      url: "",
      uuid_archivo: null,
      id_unidad: null,
    };
    uploadType = "url";
    uploadedFileName = "";
    uploadError = "";
    validationError = "";
  }

  $effect(() => {
    if (!isOpen) {
      resetForm();
    }
  });

  function handleUploadTypeChange() {
    uploadError = "";
    validationError = "";
    if (uploadType === "url") {
      formData.uuid_archivo = null;
      uploadedFileName = "";
    } else {
      formData.url = "";
    }
  }

  function handleClose() {
    resetForm();
    onClose();
  }

  async function handleFileUpload(e: Event) {
    const input = e.target as HTMLInputElement;
    if (!input.files || input.files.length === 0) return;

    const file = input.files[0];
    isUploading = true;
    uploadError = "";
    validationError = "";

    const payload = new FormData();
    payload.append("archivo", file);
    if (idCurso) {
      payload.append("id_curso", String(idCurso));
    }
    if (formData.id_unidad) {
      payload.append("id_unidad", String(formData.id_unidad));
    }
    if (idPrograma) {
      payload.append("id_programa", String(idPrograma));
    }
    if (formData.titulo) {
      payload.append("titulo", formData.titulo);
    }
    if (formData.autor) {
      payload.append("autor", formData.autor);
    }

    try {
      const response = await axios.post("/api/bibliografias/archivo", payload, {
        headers: { "Content-Type": "multipart/form-data" }
      });
      formData.uuid_archivo = response.data.uuid_archivo;
      formData.url = "";
      uploadedFileName = response.data.nombre_original || file.name;
    } catch (err: any) {
      uploadError = err.response?.data?.message || "Error al subir el archivo.";
      formData.uuid_archivo = null;
      uploadedFileName = "";
      input.value = "";
    } finally {
      isUploading = false;
    }
  }

  function normalizarUrl(raw: string): string {
    let trimmed = raw.trim();
    if (!trimmed) return "";
    // Evitar doble protocolo accidental (ej. https://https://...)
    trimmed = trimmed.replace(/^(https?:\/\/)+/i, (match) =>
      match.toLowerCase().startsWith("http://") ? "http://" : "https://",
    );
    if (!/^https?:\/\//i.test(trimmed)) {
      trimmed = "https://" + trimmed;
    }
    return trimmed;
  }

  function handleSave() {
    validationError = "";

    if (!formData.autor.trim()) {
      formData.autor = "S/A";
    }

    if (formData.url === "https://") {
      formData.url = "";
    }

    if (formData.url) {
      formData.url = normalizarUrl(formData.url);
    }

    if (!formData.es_bibliografia_uta) {
      if (uploadType === "url") {
        formData.uuid_archivo = null;
      } else {
        formData.url = "";
      }

      if (!formData.url && !formData.uuid_archivo) {
        validationError = "Debe proveer una URL externa o subir un archivo físico.";
        return;
      }
      if (formData.url && formData.uuid_archivo) {
        validationError = "Debe proveer solo una URL o un archivo físico, no ambos.";
        return;
      }
    } else {
      formData.url = "";
      formData.uuid_archivo = null;
    }

    onSave({ ...formData });
    if (closeOnSave) {
      handleClose();
    }
  }
</script>

{#if isOpen}
<div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50 backdrop-blur-sm">
  <div class="bg-white rounded-xl shadow-2xl w-full max-w-2xl max-h-[90vh] flex flex-col overflow-hidden">
    <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-slate-50">
      <h2 class="text-xl font-bold text-slate-800">Agregar Bibliografía</h2>
      <button type="button" onclick={handleClose} class="text-slate-400 hover:text-slate-600">✕</button>
    </div>

    <div class="p-6 overflow-y-auto flex-1 space-y-5">
      
      <div>
        <label for="bib-titulo" class="block text-sm font-semibold text-slate-700 mb-1">Título *</label>
        <input id="bib-titulo" type="text" bind:value={formData.titulo} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="Título del libro o documento">
      </div>

      <div>
        <label for="bib-autor" class="block text-sm font-semibold text-slate-700 mb-1">Autor</label>
        <input id="bib-autor" type="text" bind:value={formData.autor} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="Deja vacío para S/A">
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
          <label for="bib-anio" class="block text-sm font-semibold text-slate-700 mb-1">Año *</label>
          <input id="bib-anio" type="number" bind:value={formData.anio} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" min="1900" max="2100">
        </div>

        <div>
          <label for="bib-editorial" class="block text-sm font-semibold text-slate-700 mb-1">Editorial (Opcional)</label>
          <input id="bib-editorial" type="text" bind:value={formData.editorial} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
        </div>
      </div>
      
      <div>
        <label for="bib-unidad" class="block text-sm font-semibold text-slate-700 mb-1">Unidad asociada (Opcional)</label>
        <select id="bib-unidad" bind:value={formData.id_unidad} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <option value={null}>-- General / Todo el curso --</option>
          {#each unidades as uni}
            <option value={uni.numero}>Unidad {uni.numero}: {nombreUnidad(uni.titulo)}</option>
          {/each}
        </select>
      </div>

      <div>
        <label for="bib-cita" class="block text-sm font-semibold text-slate-700 mb-1">Cita (Opcional)</label>
        <textarea id="bib-cita" bind:value={formData.cita} rows="2" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="Formato APA, IEEE, etc."></textarea>
      </div>

      <div class="pt-4 border-t border-slate-200">
        <label class="flex items-center space-x-2 cursor-pointer mb-4">
          <input type="checkbox" bind:checked={formData.es_bibliografia_uta} class="rounded border-slate-300 text-blue-600 shadow-sm focus:border-blue-300 focus:ring focus:ring-blue-200 focus:ring-opacity-50">
          <span class="text-sm font-semibold text-slate-700">Este recurso pertenece a las bases de datos oficiales de la UTA</span>
        </label>

        {#if !formData.es_bibliografia_uta}
          <div class="p-4 bg-slate-50 border border-slate-200 rounded-lg space-y-4">
            
            <div>
              <label for="bib-tipo-recurso" class="block text-sm font-semibold text-slate-700 mb-1">Quiero proveer un...</label>
              <select id="bib-tipo-recurso" bind:value={uploadType} onchange={handleUploadTypeChange} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
                <option value="url">Enlace / URL Externa</option>
                <option value="file">Archivo Físico (PDF, DOCX, etc.)</option>
              </select>
            </div>
            
            {#if uploadType === 'url'}
              <div>
                <label for="bib-url" class="block text-sm font-semibold text-slate-700 mb-1">URL Externa</label>
                <input id="bib-url" type="url" bind:value={formData.url} class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="https://...">
              </div>
            {:else}
              <div>
                <label for="bib-archivo" class="block text-sm font-semibold text-slate-700 mb-1">Subir Archivo Físico</label>
                <input id="bib-archivo" type="file" onchange={handleFileUpload} disabled={isUploading} class="w-full text-sm border border-slate-300 rounded-lg file:mr-4 file:py-2 file:px-4 file:rounded-l-lg file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100 cursor-pointer disabled:opacity-50" accept=".pdf,.doc,.docx,.ppt,.pptx,.odt,.odp,.rtf,.txt,.epub">
                {#if isUploading}
                  <p class="text-xs text-blue-600 mt-2 font-medium">Subiendo archivo, por favor espera...</p>
                {/if}
                {#if formData.uuid_archivo}
                  <p class="text-xs text-green-600 mt-2 font-medium">✓ Archivo adjuntado correctamente{uploadedFileName ? `: ${uploadedFileName}` : '.'}</p>
                {/if}
                {#if uploadError}
                  <p class="text-xs text-red-600 mt-2 font-medium" role="alert">{uploadError}</p>
                {/if}
              </div>
            {/if}
          </div>
        {:else}
          <div class="p-4 bg-blue-50 border border-blue-200 rounded-lg">
            <p class="text-sm text-blue-800">Los estudiantes recibirán instrucciones automáticas para buscar este título en los portales oficiales de la universidad (Ej: e-Libro, EBSCO).</p>
          </div>
        {/if}

        {#if validationError || serverError}
          <p class="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-700" role="alert">
            {validationError || serverError}
          </p>
        {/if}
      </div>
    </div>

    <div class="px-6 py-4 border-t border-slate-100 flex justify-end gap-3 bg-slate-50">
      <button type="button" onclick={handleClose} disabled={submitting} class="px-4 py-2 text-sm font-medium text-slate-600 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 disabled:opacity-50">
        Cancelar
      </button>
      <button type="button" onclick={handleSave} disabled={isUploading || submitting || !formData.titulo.trim()} class="px-4 py-2 text-sm font-medium text-white bg-blue-600 rounded-lg hover:bg-blue-700 disabled:opacity-50">
        {submitting ? 'Guardando...' : 'Guardar Bibliografía'}
      </button>
    </div>
  </div>
</div>
{/if}
