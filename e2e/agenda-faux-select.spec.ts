import { test, expect, Page } from '@playwright/test';

// L'agenda est public : pas de session nécessaire
test.use({ storageState: { cookies: [], origins: [] } });

// L'agenda ne propose que les années récentes : on part de l'année en cours
const annee = new Date().getFullYear();
const agendaJuin = `/agenda.html?month=6&year=${annee}`;

const selecteurCommission = (page: Page) => page.locator('.faux-select').nth(0);
const selecteurMois = (page: Page) => page.locator('.faux-select').nth(1);
const options = (page: Page, index: number) =>
  page.locator('.faux-select').nth(index).locator('a:not(.up)');
const mois = (page: Page, nom: string, anneeMois = annee) =>
  selecteurMois(page).getByRole('link', { name: new RegExp(`${nom} ${anneeMois}`, 'i') });

// Contact tactile brut (Chromium) : glissement ou pincement, que Playwright ne sait pas simuler
async function toucher(page: Page, etapes: { type: 'touchStart' | 'touchMove' | 'touchEnd'; points: { x: number; y: number }[] }[]) {
  const cdp = await page.context().newCDPSession(page);
  for (const etape of etapes) {
    await cdp.send('Input.dispatchTouchEvent', {
      type: etape.type,
      touchPoints: etape.points.map((point, id) => ({ ...point, id })),
    });
  }
}

test.describe('Agenda sur mobile (écran tactile)', () => {
  test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

  test('Toucher le sélecteur de commission permet de choisir une commission', async ({ page }) => {
    await page.goto(agendaJuin);

    await selecteurCommission(page).locator('a.up').tap();
    await expect(options(page, 0).first()).toBeVisible();

    // La liste reste ouverte le temps de toucher l'option
    // La première option du sélecteur de commission est la première commission (« Toutes les sorties » est le choix courant)
    await options(page, 0).first().tap();

    await expect(page).toHaveURL(new RegExp(`/agenda/[^/]+\\.html\\?month=6&year=${annee}$`));
  });

  test('Toucher le sélecteur de mois permet de choisir un mois', async ({ page }) => {
    await page.goto(agendaJuin);

    await selecteurMois(page).locator('a.up').tap();
    await expect(mois(page, 'Juillet')).toBeVisible();
    await mois(page, 'Juillet').tap();

    await expect(page).toHaveURL(new RegExp(`agenda\\.html\\?month=7&year=${annee}$`));
  });

  test('Choisir un mois conserve la commission', async ({ page }) => {
    await page.goto(agendaJuin);
    await selecteurCommission(page).locator('a.up').tap();
    await options(page, 0).first().tap();
    await expect(page).toHaveURL(/\/agenda\/[^/]+\.html/);
    await page.waitForLoadState('load');
    const commission = new URL(page.url()).pathname;

    await selecteurMois(page).locator('a.up').tap();
    await mois(page, 'Juillet').tap();

    await expect(page).toHaveURL(new RegExp(`${commission.replace(/\./g, '\\.')}\\?month=7&year=${annee}$`));
  });

  test('Toucher en dehors du sélecteur referme la liste sans naviguer', async ({ page }) => {
    await page.goto(agendaJuin);

    await selecteurCommission(page).locator('a.up').tap();
    await expect(options(page, 0).first()).toBeVisible();

    await page.locator('.agenda-date').tap();

    await expect(options(page, 0).first()).toBeHidden();
    await expect(page).toHaveURL(new RegExp(`agenda\\.html\\?month=6&year=${annee}$`));
  });

  test('Retoucher le choix courant referme la liste', async ({ page }) => {
    await page.goto(agendaJuin);
    const courant = selecteurCommission(page).locator('a.up');

    await courant.tap();
    await expect(options(page, 0).first()).toBeVisible();
    await expect(courant).toHaveAttribute('aria-expanded', 'true');

    await courant.tap();
    await expect(options(page, 0).first()).toBeHidden();
    await expect(courant).toHaveAttribute('aria-expanded', 'false');
  });

  test('Un défilement ou un deuxième doigt hors de la liste ne la referment pas', async ({ page }) => {
    await page.goto(agendaJuin);
    await selecteurCommission(page).locator('a.up').tap();
    await expect(options(page, 0).first()).toBeVisible();

    const zone = await page.locator('.agenda-date').boundingBox();
    const x = zone!.x + zone!.width / 2;
    const y = zone!.y + zone!.height / 2;

    // Glissement commencé hors de la liste
    await toucher(page, [
      { type: 'touchStart', points: [{ x, y }] },
      { type: 'touchMove', points: [{ x, y: y - 40 }] },
      { type: 'touchMove', points: [{ x, y: y - 80 }] },
      { type: 'touchEnd', points: [] },
    ]);
    await expect(options(page, 0).first()).toBeVisible();

    // Pincement : deux doigts posés hors de la liste
    await toucher(page, [
      { type: 'touchStart', points: [{ x, y }] },
      { type: 'touchStart', points: [{ x, y }, { x: x + 60, y: y + 60 }] },
      { type: 'touchEnd', points: [] },
    ]);
    await expect(options(page, 0).first()).toBeVisible();
  });
});

test.describe('Agenda sur ordinateur', () => {
  test('Le survol ouvre la liste et la sortie de la souris la referme', async ({ page }) => {
    await page.goto(agendaJuin);

    await selecteurCommission(page).hover();
    await expect(options(page, 0).first()).toBeVisible();

    await page.locator('.agenda-date').hover();
    await expect(options(page, 0).first()).toBeHidden();
  });

  test('Le clavier ouvre la liste et Échap depuis une option la referme en rendant le focus', async ({ page }) => {
    await page.goto(agendaJuin);
    const courant = selecteurMois(page).locator('a.up');

    await courant.focus();
    await expect(mois(page, 'Juillet')).toBeVisible();

    await page.keyboard.press('Tab');
    await expect(mois(page, 'Juillet')).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(mois(page, 'Juillet')).toBeHidden();
    await expect(courant).toBeFocused();
  });

  test('La liste ne se rouvre pas quand le navigateur rend le focus au choix courant', async ({ page }) => {
    await page.goto(agendaJuin);
    const courant = selecteurCommission(page).locator('a.up');

    await courant.click();
    await page.locator('.agenda-date').hover();
    await expect(options(page, 0).first()).toBeHidden();

    // Comme au retour sur l'onglet : le focus revient sur le choix courant sans action au clavier
    await courant.evaluate((lien: HTMLElement) => {
      lien.blur();
      lien.focus();
    });
    await expect(options(page, 0).first()).toBeHidden();
  });

  test('Ctrl/Cmd + clic sur le choix courant ouvre un nouvel onglet', async ({ page, context }) => {
    await page.goto(agendaJuin);

    const nouvelOnglet = context.waitForEvent('page');
    await selecteurCommission(page).locator('a.up').click({ modifiers: ['ControlOrMeta'] });

    await expect(await nouvelOnglet).toHaveURL(new RegExp(`agenda\\.html\\?month=6&year=${annee}$`));
  });

  test('Sans choix courant, toutes les options restent visibles', async ({ page }) => {
    // Année acceptée par l'agenda mais antérieure aux années proposées : aucun mois n'est le choix courant
    await page.goto(`/agenda.html?month=10&year=${annee - 4}`);

    await expect(selecteurMois(page).locator('a.up')).toHaveCount(0);
    await expect(mois(page, 'Janvier', annee - 3)).toBeVisible();
  });

  test('Le sélecteur de mois passe d\'une année à l\'autre', async ({ page }) => {
    // La souris sort du sélecteur avant chaque survol : sans mouvement, la page chargée ne détecte pas le survol
    await page.goto(`/agenda.html?month=12&year=${annee}`);
    await page.mouse.move(0, 0);
    await selecteurMois(page).locator('a.up').hover();
    await mois(page, 'Janvier', annee + 1).click();
    await expect(page).toHaveURL(new RegExp(`agenda\\.html\\?month=1&year=${annee + 1}$`));
    await page.waitForLoadState('load');

    await page.mouse.move(0, 0);
    await selecteurMois(page).locator('a.up').hover();
    await mois(page, 'Décembre', annee).click();
    await expect(page).toHaveURL(new RegExp(`agenda\\.html\\?month=12&year=${annee}$`));
  });
});
