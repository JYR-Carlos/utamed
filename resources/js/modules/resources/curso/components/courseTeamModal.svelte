<script lang="ts">
  /**
   * courseTeamModal — Equipo de un curso en la administración.
   *
   * Ayudantes (PERM-14): un ayudante es de un docente del curso y trabaja
   * donde él, el curso completo o sus componentes. Para registrarlo se busca a
   * la persona, se elige de qué docente es y se confirma la lista de permisos
   * que tendrá (se le pueden quitar algunos). Quitarlo aquí lo saca de todo
   * el curso. Los demás roles asignados en el curso se listan aparte, con su
   * modal de permisos.
   *
   * Autónomo: carga y muta directamente contra /admin/cursos/{id}/team.
   */
  import { router } from '@inertiajs/svelte';
  import type { Curso } from '@/types/admin.types';
  import PermissionsModal from '@/components/custom/admin/permissions-modal/PermissionsModal.svelte';
  import ListaPermisosAyudante, { type PermisoAyudante } from '@/components/docente/permisos/ListaPermisosAyudante.svelte';

  interface Props {
    isOpen: boolean;
    onClose: () => void;
    curso: Curso;
  }

  interface Miembro {
    id_usuario: number;
    nombre: string;
    role_name: string;
    rut: string;
  }

  interface Ayudante {
    id_usuario: number;
    nombre: string;
    rut: string;
    curso_completo: boolean;
    componentes: string[];
    duenos: string[];
  }

  interface Dueno {
    id_docente: number;
    nombre: string;
    alcance: { nivel: 'curso' | 'componentes'; componentes: string[] };
  }

  interface Candidato {
    id_usuario: number;
    nombre_completo: string;
    rut: string;
  }

  let { isOpen = $bindable(), onClose, curso }: Props = $props();

  const base = $derived(`/admin/cursos/${curso.id_curso}/team`);

  let miembros = $state<Miembro[]>([]);
  let ayudantes = $state<Ayudante[]>([]);
  let duenos = $state<Dueno[]>([]);
  let permisos = $state<PermisoAyudante[]>([]);
  let dependencias = $state<Record<string, string[]>>({});
  let isLoading = $state(false);
  let searchTerm = $state('');
  let searchResults = $state<Candidato[]>([]);
  let isSearching = $state(false);
  let debounceTimer: ReturnType<typeof setTimeout> | null = null;

  // Registro de un ayudante: persona elegida, docente dueño y lo quitado.
  let elegido = $state<Candidato | null>(null);
  let idDueno = $state<number | null>(null);
  let quitados = $state<string[]>([]);
  let errorRegistro = $state('');

  const dueno = $derived(duenos.find((d) => d.id_docente === idDueno) ?? null);

  // Permissions Modal State
  let showPermissionsModal = $state(false);
  let selectedUserForPermissions = $state<Miembro | null>(null);

  $effect(() => {
    if (isOpen && curso) {
      loadTeamMembers();
    }
  });

  async function loadTeamMembers() {
    isLoading = true;
    try {
      const res = await fetch(base, { headers: { Accept: 'application/json' } });
      const data = await res.json();
      miembros = data.miembros ?? [];
      ayudantes = data.ayudantes ?? [];
      duenos = data.duenos ?? [];
      permisos = data.permisos ?? [];
      dependencias = data.dependencias ?? {};
    } catch (error) {
      console.error('Error loading team:', error);
    } finally {
      isLoading = false;
    }
  }

  async function searchUsers() {
    if (searchTerm.length < 3) {
      searchResults = [];
      return;
    }
    isSearching = true;
    searchResults = [];

    try {
      const res = await fetch(`${base}/search-assistants?search=${encodeURIComponent(searchTerm)}`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      });
      searchResults = res.ok ? await res.json() : [];
    } catch (error) {
      console.error('Error searching assistants:', error);
    } finally {
      isSearching = false;
    }
  }

  function onSearchInput() {
    searchResults = [];
    if (debounceTimer) clearTimeout(debounceTimer);
    if (searchTerm.length >= 3) {
      debounceTimer = setTimeout(() => searchUsers(), 350);
    }
  }

  function elegir(c: Candidato) {
    elegido = c;
    idDueno = duenos.length === 1 ? duenos[0].id_docente : null;
    quitados = [];
    errorRegistro = '';
  }

  function cancelarRegistro() {
    elegido = null;
    idDueno = null;
    quitados = [];
    errorRegistro = '';
  }

  function alcanceTexto(a: Dueno['alcance']): string {
    return a.nivel === 'curso' ? 'Curso completo' : a.componentes.join(' · ');
  }

  function confirmarRegistro() {
    if (!elegido || idDueno === null) return;
    isLoading = true;
    errorRegistro = '';
    router.post(
      base,
      { id_usuario: elegido.id_usuario, role_name: 'Ayudante', id_docente_dueno: idDueno, quitados },
      {
        preserveScroll: true,
        onSuccess: () => {
          cancelarRegistro();
          searchTerm = '';
          searchResults = [];
          loadTeamMembers();
        },
        onError: (errors) => {
          errorRegistro = Object.values(errors).join(' ');
        },
        onFinish: () => {
          isLoading = false;
        },
      },
    );
  }

  function quitar(id_usuario: number, nombre: string, role_name: string) {
    if (!confirm(`¿Quitar a ${nombre} (${role_name}) del equipo?`)) return;

    isLoading = true;
    router.delete(`${base}/${id_usuario}`, {
      data: { role_name },
      preserveScroll: true,
      onSuccess: () => {
        loadTeamMembers();
      },
      onFinish: () => {
        isLoading = false;
      },
    });
  }

  function openPermissions(member: Miembro) {
    selectedUserForPermissions = member;
    showPermissionsModal = true;
  }
</script>

{#if isOpen}
  <div
    class="modal-backdrop"
    onclick={(e) => e.target === e.currentTarget && onClose()}
    role="presentation"
  >
    <div class="modal-content" role="dialog" aria-modal="true">
      <div class="modal-header">
        <div>
          <h2 class="modal-title">Equipo Docente</h2>
          <p class="modal-subtitle">{curso.cod_curso} - {curso.nombre || 'Sin nombre'}</p>
        </div>
        <button onclick={onClose} class="close-button">✕</button>
      </div>

      <div class="modal-body">
        <div class="add-member-section">
          <h3>Agregar Ayudante</h3>
          {#if duenos.length === 0 && !isLoading}
            <p class="hint">
              Ningún docente de este curso puede tener ayudantes todavía: hace falta un titular del curso o de alguna
              componente.
            </p>
          {:else if !elegido}
            <div class="search-box">
              <input
                type="text"
                bind:value={searchTerm}
                placeholder="Buscar por nombre o RUT..."
                class="search-input"
                oninput={onSearchInput}
                onkeydown={(e) => e.key === 'Enter' && searchUsers()}
              />
              <button onclick={searchUsers} class="btn-search" disabled={isSearching || searchTerm.length < 3}>
                {isSearching ? '...' : 'Buscar'}
              </button>
            </div>

            {#if searchResults.length > 0}
              <div class="search-results">
                {#each searchResults as result (result.id_usuario)}
                  <div class="result-item">
                    <div class="user-info">
                      <span class="user-name">{result.nombre_completo}</span>
                      <span class="user-rut">{result.rut}</span>
                    </div>
                    <button onclick={() => elegir(result)} class="btn-add">Elegir</button>
                  </div>
                {/each}
              </div>
            {:else if !isSearching && searchTerm.length >= 3}
              <p class="hint">No hay nadie con ese nombre o RUT que pueda ser ayudante de este curso.</p>
            {/if}
          {:else}
            <div class="chosen">
              <div class="user-info">
                <span class="user-name">{elegido.nombre_completo}</span>
                <span class="user-rut">{elegido.rut}</span>
              </div>
              <button class="btn-link" onclick={cancelarRegistro}>Elegir a otra persona</button>
            </div>

            <label class="field">
              <span class="field-label">¿De qué docente es ayudante?</span>
              <select class="search-input" bind:value={idDueno}>
                <option value={null} disabled>Elige un docente</option>
                {#each duenos as d (d.id_docente)}
                  <option value={d.id_docente}>{d.nombre} — {alcanceTexto(d.alcance)}</option>
                {/each}
              </select>
            </label>

            {#if dueno}
              <p class="hint">Trabajará en: {alcanceTexto(dueno.alcance)}.</p>
              <ListaPermisosAyudante {permisos} {dependencias} bind:quitados />
            {/if}

            {#if errorRegistro}
              <p class="error" role="alert">{errorRegistro}</p>
            {/if}

            <div class="confirm-actions">
              <button class="btn-close" onclick={cancelarRegistro} disabled={isLoading}>Cancelar</button>
              <button class="btn-confirm" onclick={confirmarRegistro} disabled={isLoading || !dueno}>
                Confirmar registro
              </button>
            </div>
          {/if}
        </div>

        <div class="divider"></div>

        <div class="current-team-section">
          <h3>Ayudantes</h3>
          {#if isLoading}
            <div class="loading-state">Cargando...</div>
          {:else if ayudantes.length === 0}
            <div class="empty-state">No hay ayudantes asignados.</div>
          {:else}
            <div class="team-list">
              {#each ayudantes as a (a.id_usuario)}
                <div class="team-member">
                  <div class="member-info">
                    <span class="member-name">{a.nombre}</span>
                    <span class="member-role badge">{a.curso_completo ? 'Curso completo' : a.componentes.join(' · ')}</span>
                    {#if a.duenos.length > 0}
                      <span class="user-rut">Ayudante de {a.duenos.join(' y ')}</span>
                    {/if}
                  </div>
                  <div class="member-actions">
                    <button onclick={() => quitar(a.id_usuario, a.nombre, 'Ayudante')} class="btn-remove" title="Quitar del curso">
                      ✕
                    </button>
                  </div>
                </div>
              {/each}
            </div>
          {/if}
        </div>

        {#if miembros.length > 0}
          <div class="divider"></div>
          <div class="current-team-section">
            <h3>Otros roles en el curso</h3>
            <div class="team-list">
              {#each miembros as member (`${member.id_usuario}-${member.role_name}`)}
                <div class="team-member">
                  <div class="member-info">
                    <span class="member-name">{member.nombre}</span>
                    <span class="member-role badge">{member.role_name}</span>
                  </div>
                  <div class="member-actions">
                    <button
                      onclick={() => openPermissions(member)}
                      class="btn-permissions"
                      title="Gestionar Permisos"
                    >
                      <svg
                        xmlns="http://www.w3.org/2000/svg"
                        width="16"
                        height="16"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        ><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path
                          d="M7 11V7a5 5 0 0 1 10 0v4"
                        ></path></svg
                      >
                    </button>
                    <button onclick={() => quitar(member.id_usuario, member.nombre, member.role_name)} class="btn-remove" title="Quitar">
                      ✕
                    </button>
                  </div>
                </div>
              {/each}
            </div>
          </div>
        {/if}
      </div>

      <div class="modal-footer">
        <button onclick={onClose} class="btn-close">Cerrar</button>
      </div>
    </div>
  </div>
{/if}

{#if selectedUserForPermissions}
  <PermissionsModal
    bind:isOpen={showPermissionsModal}
    onClose={() => {
      showPermissionsModal = false;
      selectedUserForPermissions = null;
      loadTeamMembers();
    }}
    usuario={{
      id_usuario: selectedUserForPermissions.id_usuario,
      username: selectedUserForPermissions.nombre,
      esta_activo: true,
    }}
  />
{/if}

<style>
  .modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.3);
    backdrop-filter: blur(4px);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 50;
    padding: 1rem;
  }
  .modal-content {
    background: var(--background-color-white, white);
    border-radius: 12px;
    max-width: 640px;
    width: 100%;
    max-height: 85vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-shadow:
      0 4px 6px -1px rgba(0, 0, 0, 0.1),
      0 2px 4px -1px rgba(0, 0, 0, 0.06);
  }
  .modal-header {
    padding: 1.25rem;
    border-bottom: 1px solid var(--color-gray-100, #f3f4f6);
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
  }
  .modal-title {
    font-size: 1.25rem;
    font-weight: 600;
    color: var(--color-gray-900, #111827);
    margin: 0;
  }
  .modal-subtitle {
    font-size: 0.875rem;
    color: var(--color-gray-500, #6b7280);
    margin: 0.25rem 0 0 0;
  }
  .close-button {
    background: none;
    border: none;
    font-size: 1.5rem;
    line-height: 1;
    color: var(--color-gray-400, #9ca3af);
    cursor: pointer;
    padding: 0.25rem;
  }
  .close-button:hover {
    color: var(--color-gray-900, #111827);
  }

  .modal-body {
    padding: 1.25rem;
    overflow-y: auto;
  }
  .divider {
    height: 1px;
    background: var(--background-color-gray-200, #e5e7eb);
    margin: 1.5rem 0;
  }

  h3 {
    font-size: 0.875rem;
    font-weight: 600;
    color: var(--color-gray-700, #374151);
    text-transform: uppercase;
    letter-spacing: 0.05em;
    margin: 0 0 1rem 0;
  }

  /* Search */
  .search-box {
    display: flex;
    gap: 0.5rem;
    margin-bottom: 1rem;
  }
  .search-input {
    flex: 1;
    padding: 0.5rem 0.75rem;
    border: 1px solid var(--color-gray-300, #d1d5db);
    border-radius: 6px;
    font-size: 0.875rem;
    color: var(--color-gray-800, #1f2937) !important;
  }
  .btn-search {
    padding: 0.5rem 1rem;
    background: var(--background-color-gray-100, #f3f4f6);
    border: 1px solid var(--color-gray-300, #d1d5db);
    border-radius: 6px;
    font-weight: 500;
    cursor: pointer;
    color: var(--color-gray-700, #374151);
  }
  .btn-search:hover:not(:disabled) {
    background: var(--background-color-gray-200, #e5e7eb);
  }

  .search-results {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    max-height: 200px;
    overflow-y: auto;
    border: 1px solid var(--color-gray-200, #e5e7eb);
    border-radius: 6px;
    padding: 0.5rem;
  }
  .result-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.5rem;
    background: var(--background-color-gray-50, #f9fafb);
    border-radius: 4px;
  }
  .user-info {
    display: flex;
    flex-direction: column;
  }
  .user-name {
    font-weight: 500;
    font-size: 0.875rem;
    color: var(--color-gray-900, #111827);
  }
  .user-rut {
    font-size: 0.75rem;
    color: var(--color-gray-500, #6b7280);
  }
  .btn-add {
    padding: 0.25rem 0.75rem;
    background: var(--background-color-emerald-50, #ecfdf5);
    color: var(--color-emerald-600, #059669);
    border: 1px solid var(--color-emerald-200, #a7f3d0);
    border-radius: 9999px;
    font-size: 0.75rem;
    font-weight: 600;
    cursor: pointer;
  }
  .btn-add:hover {
    background: var(--background-color-emerald-100, #d1fae5);
  }

  /* Team List */
  .team-list {
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
  }
  .team-member {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.75rem;
    background: var(--background-color-white, white);
    border: 1px solid var(--color-gray-200, #e5e7eb);
    border-radius: 8px;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
  }
  .member-info {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
  }
  .member-name {
    font-weight: 500;
    color: var(--color-gray-900, #111827);
  }
  .badge {
    display: inline-block;
    padding: 0.125rem 0.5rem;
    background: var(--background-color-blue-50, #eff6ff);
    color: var(--color-blue-700, #1d4ed8);
    font-size: 0.75rem;
    font-weight: 500;
    border-radius: 9999px;
    width: fit-content;
  }

  .member-actions {
    display: flex;
    align-items: center;
    gap: 0.5rem;
  }
  .btn-permissions {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--background-color-gray-100, #f3f4f6);
    border: 1px solid var(--color-gray-200, #e5e7eb);
    color: var(--color-gray-600, #4b5563);
    cursor: pointer;
    border-radius: 6px;
  }
  .btn-permissions:hover {
    background: var(--background-color-gray-200, #e5e7eb);
    color: var(--color-gray-900, #111827);
  }

  .btn-remove {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: none;
    border: none;
    color: var(--color-gray-400, #9ca3af);
    cursor: pointer;
    border-radius: 6px;
    font-size: 1rem;
  }
  .btn-remove:hover {
    background: var(--background-color-red-100, #fee2e2);
    color: var(--color-red-600, #dc2626);
  }

  .empty-state {
    text-align: center;
    color: var(--color-gray-500, #6b7280);
    font-size: 0.875rem;
    padding: 1rem;
    border: 1px dashed var(--color-gray-300, #d1d5db);
    border-radius: 6px;
  }
  .loading-state {
    text-align: center;
    color: var(--color-gray-500, #6b7280);
    padding: 1rem;
  }

  .modal-footer {
    padding: 1rem;
    border-top: 1px solid var(--color-gray-100, #f3f4f6);
    display: flex;
    justify-content: flex-end;
  }
  .btn-close {
    padding: 0.5rem 1rem;
    background: var(--background-color-white, white);
    border: 1px solid var(--color-gray-300, #d1d5db);
    border-radius: 6px;
    font-weight: 500;
    color: var(--color-gray-700, #374151);
    cursor: pointer;
  }
  .btn-close:hover {
    background: var(--background-color-gray-50, #f9fafb);
    border-color: var(--color-gray-400, #9ca3af);
  }
  .hint {
    font-size: 0.8125rem;
    color: var(--color-gray-600, #4b5563);
    margin: 0.5rem 0;
  }
  .error {
    font-size: 0.8125rem;
    color: var(--color-red-700, #b91c1c);
    margin: 0.5rem 0;
  }
  .chosen {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.75rem;
    padding: 0.625rem 0.75rem;
    background: var(--background-color-gray-50, #f9fafb);
    border-radius: 6px;
    margin-bottom: 0.75rem;
  }
  .btn-link {
    background: none;
    border: none;
    color: var(--color-blue-700, #1d4ed8);
    font-size: 0.8125rem;
    cursor: pointer;
  }
  .field {
    display: flex;
    flex-direction: column;
    gap: 0.375rem;
    margin-bottom: 0.5rem;
  }
  .field-label {
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--color-gray-700, #374151);
  }
  .confirm-actions {
    display: flex;
    justify-content: flex-end;
    gap: 0.5rem;
    margin-top: 1rem;
  }
  .btn-confirm {
    padding: 0.5rem 1rem;
    background: var(--color-blue-700, #1d4ed8);
    color: white;
    border: none;
    border-radius: 6px;
    font-weight: 500;
    cursor: pointer;
  }
  .btn-confirm:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
</style>
