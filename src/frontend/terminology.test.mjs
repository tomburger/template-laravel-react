import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';

let server;
let i18n;
const terminology = {
  cs: { memberSingular: 'Pěstitel', memberPlural: 'Pěstitelé', unitSingular: 'Záhonek', unitPlural: 'Záhonky' },
  en: { memberSingular: 'Grower', memberPlural: 'Growers', unitSingular: 'Bed', unitPlural: 'Beds' },
};

before(async () => {
  globalThis.document = {
    querySelector: (selector) => selector === 'meta[name="terminology"]'
      ? { getAttribute: () => JSON.stringify(terminology) }
      : null,
  };
  globalThis.localStorage = { getItem: () => null };
  server = await createServer({
    configFile: false,
    root: fileURLToPath(new URL('../', import.meta.url)),
    server: { middlewareMode: true, hmr: false },
    appType: 'custom',
  });
  ({ default: i18n } = await server.ssrLoadModule('/frontend/i18n.ts'));
});

after(async () => {
  await server?.close();
  delete globalThis.document;
  delete globalThis.localStorage;
});

test('uses configured Czech forms in labels and interpolated confirmations', () => {
  assert.equal(i18n.t('adminMembers.title', { lng: 'cs' }), 'Pěstitelé');
  assert.equal(i18n.t('adminSeasonDetail.unit', { lng: 'cs' }), 'Záhonek');
  assert.equal(i18n.t('adminMembers.confirmDelete', { lng: 'cs', name: 'Jana' }),
    'Smazat záznam? Pěstitel: „Jana“. Uživatelský účet zůstane zachován.');
  assert.match(i18n.t('adminSeasons.copied', { lng: 'cs', members: 2, units: 5 }),
    /Pěstitelé: 2, Záhonky: 5/);
});

test('uses configured English forms and resolves names independently', () => {
  assert.equal(i18n.t('adminMembers.title', { lng: 'en' }), 'Growers');
  assert.equal(i18n.t('adminSeasonDetail.unit', { lng: 'en' }), 'Bed');
  assert.match(i18n.t('home.confirmCancelAllocation', { lng: 'en', unit: 'A1', season: 'Summer' }),
    /Bed: A1/);
});

test('uses configured terminology in switch and swap labels in both languages', () => {
  for (const [lng, singular, plural] of [['cs', 'Záhonek', 'Záhonky'], ['en', 'Bed', 'Beds']]) {
    for (const key of ['plotSwitch.title', 'plotSwitch.current', 'plotSwitch.saveFailed', 'allocationSwap.exchange', 'allocationSwap.proposerPlot', 'allocationSwap.recipientPlot']) {
      assert.match(i18n.t(key, { lng, current: 'A1', next: 'A2' }), new RegExp(singular), `${lng}: ${key}`);
    }
    for (const key of ['plotSwitch.choose', 'allocationSwap.title', 'allocationSwap.proposalFailed', 'allocationSwap.reviewTitle',
      'allocationSwap.loadFailed', 'allocationSwap.responseFailed', 'allocationSwap.withdrawFailed', 'allocationSwap.ownerTitle',
      'allocationSwap.noOwnerRequests', 'allocationSwap.ownerLoadFailed', 'allocationSwap.ownerRemoveFailed']) {
      assert.match(i18n.t(key, { lng }), new RegExp(plural), `${lng}: ${key}`);
    }
  }
  assert.match(i18n.t('allocationSwap.recipientPaymentSummary', {
    lng: 'cs', name: 'Jana', old: '10', paid: '5', price: '20',
  }), /Pěstitel Jana — cena: 10; přiřazené platby: 5; po výměně: 20/);
});

test('also supports terms of different grammatical genders', () => {
  i18n.addResourceBundle('cs', 'translation', { terminology: {
    memberSingular: 'Návštěvník', memberPlural: 'Návštěvníci',
    unitSingular: 'Sedadlo', unitPlural: 'Sedadla',
  } }, true, true);
  assert.equal(i18n.t('home.selectUnitFor', { lng: 'cs', season: 'Léto' }),
    'Sedadlo: výběr pro sezónu Léto');
  assert.equal(i18n.t('adminSeasons.copied', { lng: 'cs', members: 1, units: 5 }),
    'Sezóna vytvořena. Zkopírované zápisy — Návštěvníci: 1, Sedadla: 5.');
  assert.equal(i18n.t('allocationSwap.exchange', { lng: 'cs', current: 'A1', next: 'A2' }),
    'Sedadlo — současné přidělení: A1; navržené: A2.');
  assert.equal(i18n.t('plotSwitch.choose', { lng: 'cs' }),
    'Sedadla: vyberte volnou položku nebo obsazenou pro návrh výměny');
});

test('rejects missing and malformed terminology instead of silently substituting defaults', async () => {
  globalThis.document.querySelector = () => null;
  await assert.rejects(server.ssrLoadModule('/frontend/config.ts?missing'), /Missing terminology configuration/);

  globalThis.document.querySelector = () => ({ getAttribute: () => JSON.stringify({
    ...terminology, cs: { ...terminology.cs, memberPlural: '' },
  }) });
  await assert.rejects(server.ssrLoadModule('/frontend/config.ts?invalid'), /Invalid terminology configuration/);
});
