import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';

let server;
let resolveHelpContent;

const terms = {
  cs: { memberSingular: 'Pěstitel', memberPlural: 'Pěstitelé', unitSingular: 'Záhonek', unitPlural: 'Záhonky' },
  en: { memberSingular: 'Grower', memberPlural: 'Growers', unitSingular: 'Bed', unitPlural: 'Beds' },
};

const getHelpContent = (path, language, user) =>
  resolveHelpContent(path, language, user, terms[language] ?? terms.en);

before(async () => {
  server = await createServer({
    configFile: false,
    root: fileURLToPath(new URL('../../', import.meta.url)),
    server: { middlewareMode: true, hmr: false },
    appType: 'custom',
  });
  ({ getHelpContent: resolveHelpContent } = await server.ssrLoadModule('/frontend/components/helpContent.ts'));
});

after(async () => {
  await server?.close();
});

const user = {
  is_admin: false,
  is_content_manager: false,
  is_community_manager: false,
  is_pricing_manager: false,
  is_location_owner: false,
  is_season_owner: false,
};

test('resolves every routed page in both languages', () => {
  const paths = [
    '/', '/login', '/register', '/verify-email', '/resend-verification',
    '/forgot-password', '/reset-password', '/admin/users', '/admin/locations',
    '/admin/locations/1', '/admin/locations/1/layout', '/admin/members',
    '/admin/seasons', '/admin/seasons/1', '/admin/seasons/1/enrollments',
    '/admin/pricing', '/admin/payments', '/admin/payments/1',
  ];

  for (const path of paths) {
    for (const language of ['en', 'cs']) {
      const content = getHelpContent(path, language, {
        ...user, is_admin: true, is_content_manager: true, is_community_manager: true,
        is_pricing_manager: true, is_location_owner: true, is_season_owner: true,
      });
      assert.match(content, /^# /, `${path} (${language})`);
      assert.doesNotMatch(content, /\{\{(?:member|unit)/, `${path} (${language})`);
    }
  }
  assert.match(getHelpContent('/admin/locations/1/layout', 'en', null), /^# Location layout/);
  assert.match(getHelpContent('/admin/seasons/1/enrollments', 'en', null), /^# Season enrollments/);
});

test('combines only the current user roles and responds to role changes', () => {
  const promoted = { ...user, is_admin: true, is_content_manager: true };
  const content = getHelpContent('/admin/users', 'en', promoted);
  assert.match(content, /# Managing accounts/);
  assert.match(content, /# User register/);

  const demoted = getHelpContent('/admin/users', 'en', { ...promoted, is_content_manager: false });
  assert.match(demoted, /# Managing accounts/);
  assert.doesNotMatch(demoted, /# User register/);
});

test('changes language and adds or removes ownership guidance', () => {
  const owner = { ...user, is_location_owner: true, is_season_owner: true };
  const content = getHelpContent('/', 'cs', owner);
  assert.match(content, /# Domovská stránka/);
  assert.match(content, /# Vaše lokality/);
  assert.match(content, /# Vaše sezóny/);

  const noOwnership = getHelpContent('/', 'en', user);
  assert.match(noOwnership, /# Home/);
  assert.doesNotMatch(noOwnership, /# Your locations|# Your seasons/);
});

test('reports missing pages and missing general translations', () => {
  assert.throws(() => getHelpContent('/unknown', 'en', user), /No help page/);
  assert.throws(() => getHelpContent('/', 'missing', user), /Missing general help/);
});

test('uses configured standalone terminology in general and role-specific help', () => {
  const content = getHelpContent('/admin/locations/1', 'cs', { ...user, is_location_owner: true });
  assert.match(content, /# Záhonky/);
  assert.match(content, /# Záhonky: správa/);
  assert.doesNotMatch(content, /\{\{(?:member|unit)/);

  const members = getHelpContent('/admin/members', 'en', { ...user, is_community_manager: true });
  assert.match(members, /# Growers/);
  assert.match(members, /# Growers: management/);
  assert.doesNotMatch(members, /\{\{(?:member|unit)/);
});

test('uses configured unit terminology in swap guidance', () => {
  for (const [language, singular, plural] of [['cs', 'Záhonek', 'Záhonky'], ['en', 'Bed', 'Beds']]) {
    const home = getHelpContent('/', language, user);
    const season = getHelpContent('/admin/seasons/1', language, { ...user, is_season_owner: true });
    assert.match(home, new RegExp(`\\*\\*${singular}: (změnit|switch)\\*\\*`));
    assert.match(season, new RegExp(`\\*\\*${plural}:`));
    assert.doesNotMatch(home + season, /\{\{(?:member|unit)/);
  }
});
