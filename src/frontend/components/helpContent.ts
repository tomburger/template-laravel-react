import { matchPath } from 'react-router-dom';
import type { Terminology } from '../config';

const helpFiles = import.meta.glob<string>('../help/**/*.md', {
  eager: true,
  query: '?raw',
  import: 'default',
});

const pages = [
  { path: '/', name: 'home' },
  { path: '/login', name: 'login' },
  { path: '/register', name: 'register' },
  { path: '/verify-email', name: 'verify-email' },
  { path: '/resend-verification', name: 'resend-verification' },
  { path: '/forgot-password', name: 'forgot-password' },
  { path: '/reset-password', name: 'reset-password' },
  { path: '/admin/users', name: 'users' },
  { path: '/admin/locations', name: 'locations' },
  { path: '/admin/locations/:locationId', name: 'units' },
  { path: '/admin/locations/:locationId/layout', name: 'location-layout' },
  { path: '/admin/members', name: 'members' },
  { path: '/admin/seasons', name: 'seasons' },
  { path: '/admin/seasons/:seasonId', name: 'season-dashboard' },
  { path: '/admin/seasons/:seasonId/enrollments', name: 'season-enrollments' },
  { path: '/admin/pricing', name: 'pricing' },
  { path: '/admin/payments', name: 'payments' },
  { path: '/admin/payments/:paymentId', name: 'payment-detail' },
];

type HelpUser = {
  is_admin: boolean;
  is_content_manager: boolean;
  is_community_manager: boolean;
  is_pricing_manager: boolean;
  is_location_owner: boolean;
  is_season_owner: boolean;
};

export function getHelpContent(pathname: string, language: string, user: HelpUser | null, terminology: Terminology): string {
  const page = pages.find(({ path }) => matchPath({ path, end: true }, pathname));
  if (!page) {
    throw new Error(`No help page is configured for ${pathname}`);
  }

  const directory = `../help/${language}/${page.name}`;
  const general = helpFiles[`${directory}/general.md`];
  if (general === undefined) {
    throw new Error(`Missing general help for ${page.name} (${language})`);
  }

  const roles = user ? [
    'regular-user',
    ...(user.is_admin ? ['administrator'] : []),
    ...(user.is_content_manager ? ['content-manager'] : []),
    ...(user.is_community_manager ? ['community-manager'] : []),
    ...(user.is_pricing_manager ? ['pricing-manager'] : []),
    ...(user.is_location_owner ? ['location-owner'] : []),
    ...(user.is_season_owner ? ['season-owner'] : []),
  ] : [];

  return [general, ...roles.map((role) => helpFiles[`${directory}/${role}.md`])
    .filter((content): content is string => content !== undefined)].join('\n\n')
    .replace(/\{\{(memberSingular|memberPlural|unitSingular|unitPlural)\}\}/g,
      (_, key: keyof Terminology) => terminology[key].replace(/([\\`*_{}[\]()#+.!>|\-])/g, '\\$1'));
}
