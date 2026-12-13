// App name is injected server-side via a meta tag from Laravel's APP_NAME env var
export const APP_NAME =
  document.querySelector('meta[name="app-name"]')?.getAttribute('content') || 'App';

export type Terminology = {
  memberSingular: string;
  memberPlural: string;
  unitSingular: string;
  unitPlural: string;
};

const terminologyContent = document.querySelector('meta[name="terminology"]')?.getAttribute('content');
if (!terminologyContent) throw new Error('Missing terminology configuration');

const parsed: unknown = JSON.parse(terminologyContent);
const termKeys = ['memberSingular', 'memberPlural', 'unitSingular', 'unitPlural'] as const;
const isTerminology = (value: unknown): value is Terminology =>
  typeof value === 'object' && value !== null && termKeys.every((key) => {
    if (!(key in value)) return false;
    const term = value[key as keyof typeof value];
    return typeof term === 'string' && /^[\p{L}\p{M}]+(?:[ '’-][\p{L}\p{M}]+)*$/u.test(term);
  });

if (typeof parsed !== 'object' || parsed === null || !('cs' in parsed) || !('en' in parsed)
    || !isTerminology(parsed.cs) || !isTerminology(parsed.en)) {
  throw new Error('Invalid terminology configuration: provide four words or phrases per language');
}

export const TERMINOLOGY: Record<'cs' | 'en', Terminology> = { cs: parsed.cs, en: parsed.en };

export const getTerminology = (language: string): Terminology => {
  if (language === 'cs' || language === 'en') return TERMINOLOGY[language];
  throw new Error(`Unsupported terminology language: ${language}`);
};
