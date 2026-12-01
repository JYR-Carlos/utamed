import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8099';
const CURSO_ID = process.env.E2E_CURSO_ID ?? '3';
const DOCENTE_RUT = process.env.E2E_DOCENTE_RUT ?? '';
const ALUMNO_RUT = process.env.E2E_ALUMNO_RUT ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const SCREENSHOT_DIR = process.env.E2E_SCREENSHOT_DIR ?? '';

const PDF_TITLE = 'E2E Guía Clínica Diseño PDF';
const LINK_TITLE = 'E2E Documentación Oficial MDN';
const LINK_URL = 'https://developer.mozilla.org/es/docs/Web/HTTP';
const PDF_FILENAME = 'Guía Clínica Diseño.pdf';

const MINIMAL_PDF = Buffer.from(
  '%PDF-1.4\n' +
    '1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
    '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 144]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>endobj\n' +
    '4 0 obj<</Length 56>>stream\nBT /F1 18 Tf 20 80 Td (Documento PDF de prueba UTAMED) Tj ET\nendstream\nendobj\n' +
    '5 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\n' +
    'xref\n0 6\n0000000000 65535 f \n0000000009 00000 n \n0000000056 00000 n \n0000000111 00000 n \n0000000238 00000 n \n0000000344 00000 n \n' +
    'trailer<</Size 6/Root 1 0 R>>\nstartxref\n414\n%%EOF\n',
  'utf-8',
);

async function loginWithRut(page: Page, rut: string, password: string) {
  await page.goto(`${BASE_URL}/login`, { waitUntil: 'networkidle' });
  await page.locator('#rut').fill(rut);
  await page.locator('#clave').fill(password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 20_000 }),
    page.locator('form[aria-label="Ingreso"] button[type="submit"]').click(),
  ]);
}

test.describe.serial('Flujo E2E de Bibliografía (Docente + Estudiante)', () => {
  test.skip(
    !DOCENTE_RUT || !ALUMNO_RUT || !PASSWORD,
    'Define E2E_DOCENTE_RUT, E2E_ALUMNO_RUT y E2E_PASSWORD para ejecutar esta prueba E2E.',
  );

  let tempPdfPath = '';

  test.beforeAll(() => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'utamed-bib-e2e-'));
    tempPdfPath = path.join(tmpDir, PDF_FILENAME);
    fs.writeFileSync(tempPdfPath, MINIMAL_PDF);
  });

  test.afterAll(() => {
    if (tempPdfPath && fs.existsSync(tempPdfPath)) {
      fs.rmSync(path.dirname(tempPdfPath), { recursive: true, force: true });
    }
  });

  test('Docente sube PDF con tildes y enlace externo, y puede visualizar y descargar el PDF', async ({ page }) => {
    await loginWithRut(page, DOCENTE_RUT, PASSWORD);
    await page.goto(`${BASE_URL}/docente/cursos/${CURSO_ID}/biblioteca`, { waitUntil: 'networkidle' });

    await expect(page.getByRole('heading', { name: 'Biblioteca', exact: true })).toBeVisible();

    // 1. Subir PDF (incluye probar cambio de URL -> Archivo sin error "no ambos")
    await page.getByRole('button', { name: 'Agregar bibliografía' }).first().click();
    await page.locator('#bib-titulo').fill(PDF_TITLE);
    await page.locator('#bib-autor').fill('Prof. Prueba E2E');
    await page.locator('#bib-url').fill('https://temporal.ejemplo.cl/descartar');
    await page.locator('#bib-tipo-recurso').selectOption('file');

    const [uploadResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/api/bibliografias/archivo') && r.request().method() === 'POST'),
      page.locator('#bib-archivo').setInputFiles(tempPdfPath),
    ]);
    expect(uploadResp.status()).toBe(200);
    await expect(page.getByText(`✓ Archivo adjuntado correctamente: ${PDF_FILENAME}`)).toBeVisible();

    await page.getByRole('button', { name: 'Guardar Bibliografía' }).click();
    await expect(page.getByText('Bibliografía agregada correctamente.')).toBeVisible({ timeout: 15_000 });

    // 2. Verificar que el PDF aparece en la lista principal con Ver y Descargar
    const pdfItem = page.locator('li', { hasText: PDF_TITLE });
    await expect(pdfItem).toBeVisible();
    const verLink = pdfItem.getByRole('link', { name: 'Ver', exact: true });
    const descargarLink = pdfItem.getByRole('link', { name: 'Descargar', exact: true });
    await expect(verLink).toBeVisible();
    await expect(descargarLink).toBeVisible();

    const verHref = await verLink.getAttribute('href');
    expect(verHref).toMatch(/^\/api\/bibliografias\/[0-9a-f-]+\/archivo$/i);

    // 3. Verificar respuesta HTTP real de visualización inline del PDF con la sesión del docente
    const pdfResponse = await page.request.get(`${BASE_URL}${verHref}`);
    expect(pdfResponse.status()).toBe(200);
    expect(pdfResponse.headers()['content-type']).toContain('application/pdf');
    expect(pdfResponse.headers()['x-content-type-options']).toBe('nosniff');
    expect(pdfResponse.headers()['content-disposition']).toContain('inline;');
    expect(pdfResponse.headers()['content-disposition']).toContain('Guia Clinica Diseno.pdf');
    const body = await pdfResponse.body();
    expect(body.subarray(0, 5).toString('utf-8')).toBe('%PDF-');

    // 4. Verificar descarga real del PDF desde el navegador
    const [download] = await Promise.all([
      page.waitForEvent('download'),
      descargarLink.click(),
    ]);
    expect(download.suggestedFilename()).toContain('.pdf');

    // 5. Subir un enlace externo
    await page.getByRole('button', { name: 'Agregar bibliografía' }).first().click();
    await page.locator('#bib-titulo').fill(LINK_TITLE);
    await page.locator('#bib-autor').fill('MDN');
    await page.locator('#bib-tipo-recurso').selectOption('url');
    await page.locator('#bib-url').fill(LINK_URL);
    await page.getByRole('button', { name: 'Guardar Bibliografía' }).click();
    await expect(page.locator('li', { hasText: LINK_TITLE })).toBeVisible({ timeout: 15_000 });
    await expect(page.locator('li', { hasText: LINK_TITLE }).getByRole('link', { name: 'Abrir' })).toHaveAttribute(
      'href',
      LINK_URL,
    );

    if (SCREENSHOT_DIR) {
      await page.screenshot({ path: path.join(SCREENSHOT_DIR, 'e2e-docente-biblioteca.png'), fullPage: true });
    }
  });

  test('Estudiante inscrito ve el PDF y el enlace, y puede visualizar y descargar el PDF', async ({ browser }) => {
    const context = await browser.newContext({ acceptDownloads: true });
    const page = await context.newPage();

    await loginWithRut(page, ALUMNO_RUT, PASSWORD);
    await page.goto(`${BASE_URL}/estudiante/cursos/${CURSO_ID}?seccion=biblioteca`, { waitUntil: 'networkidle' });

    const pdfItem = page.locator('li', { hasText: PDF_TITLE });
    await expect(pdfItem).toBeVisible({ timeout: 15_000 });

    const verLink = pdfItem.locator('a', { hasText: 'Ver' });
    const descargarLink = pdfItem.locator('a', { hasText: 'Descargar' });
    await expect(verLink).toBeVisible();
    await expect(descargarLink).toBeVisible();

    const verHref = await verLink.getAttribute('href');
    expect(verHref).toMatch(/^\/api\/bibliografias\/[0-9a-f-]+\/archivo$/i);

    // Verificar visualización inline del PDF con la sesión del estudiante
    const pdfResponse = await page.request.get(`${BASE_URL}${verHref}`);
    expect(pdfResponse.status()).toBe(200);
    expect(pdfResponse.headers()['content-type']).toContain('application/pdf');
    expect(pdfResponse.headers()['x-content-type-options']).toBe('nosniff');
    expect(pdfResponse.headers()['content-disposition']).toContain('inline;');
    const body = await pdfResponse.body();
    expect(body.subarray(0, 5).toString('utf-8')).toBe('%PDF-');

    // Verificar descarga real desde el navegador como estudiante
    const [download] = await Promise.all([
      page.waitForEvent('download'),
      descargarLink.click(),
    ]);
    expect(download.suggestedFilename()).toContain('.pdf');

    // Verificar también el enlace externo agregado por el docente
    const linkItem = page.locator('li', { hasText: LINK_TITLE });
    await expect(linkItem).toBeVisible();
    await expect(linkItem.locator('a', { hasText: 'Abrir enlace' })).toHaveAttribute('href', LINK_URL);

    if (SCREENSHOT_DIR) {
      await page.screenshot({ path: path.join(SCREENSHOT_DIR, 'e2e-alumno-biblioteca.png'), fullPage: true });
    }

    await context.close();
  });
});
