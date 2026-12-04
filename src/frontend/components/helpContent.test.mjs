import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';

let server;
let getHelpContent;

before(async () => {
  server = await createServer({
    configFile: false,
    root: fileURLToPath(new URL('../../', import.meta.url)),
    server: { middlewareMode: true },
    appType: 'custom',
  });
  ({ getHelpContent } = await server.ssrLoadModule('/frontend/components/helpContent.ts'));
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
      assert.match(getHelpContent(path, language, null), /^# /, `${path} (${language})`);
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
