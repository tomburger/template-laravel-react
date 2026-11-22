import { composeIBAN } from 'ibantools';

export const normalizeIban = (iban: string) => iban.replace(/[\s-]+/g, '').toUpperCase();

export const ibanFromCzechBankAccount = (account: string, bankCode: string): string | null => {
  const match = /^(?:(\d{1,6})-)?(\d{1,10})$/.exec(account.trim());
  if (!match || !/^\d{4}$/.test(bankCode.trim()) || bankCode.trim() === '0000') return null;

  const bban = bankCode.trim() + (match[1] ?? '').padStart(6, '0') + match[2].padStart(10, '0');
  return composeIBAN({ countryCode: 'CZ', bban });
};
