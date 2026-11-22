import React, { useState } from 'react';
import axios from 'axios';
import { isValidIBAN } from 'ibantools';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../context/AuthContext';
import { getEndpoints } from '../services/endpoints/endpoints';
import { Location, OwnerInput, UserOption, apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import { ibanFromCzechBankAccount, normalizeIban } from '../services/czechBankAccount';
import type { CreateLocationBody } from '../services/api.schemas';
import ContentEditorsSelector from './ContentEditorsSelector';
import RightDrawer from './RightDrawer';

type Props = {
  location: Location | null;
  onClose: () => void;
  onSaved: (location: Location) => void | Promise<void>;
};

const LocationEditDrawer: React.FC<Props> = ({ location, onClose, onSaved }) => {
  const { user } = useAuth();
  const { t } = useTranslation();
  const { createLocation, updateLocation } = getEndpoints();
  const [name, setName] = useState(location?.name ?? '');
  const [variableSymbolCode, setVariableSymbolCode] = useState(location?.variable_symbol_code ?? '');
  const [paymentAccount, setPaymentAccount] = useState(location?.payment_account ?? '');
  const [paymentBankCode, setPaymentBankCode] = useState(location?.payment_bank_code ?? '');
  const [paymentIban, setPaymentIban] = useState(location?.payment_iban ?? '');
  const [syncIban, setSyncIban] = useState(() => {
    const account = location?.payment_account ?? '';
    const bankCode = location?.payment_bank_code ?? '';
    const iban = normalizeIban(location?.payment_iban ?? '');
    const calculated = ibanFromCzechBankAccount(account, bankCode);
    return (!account && !bankCode && !iban) || (!!calculated && calculated === iban);
  });
  const [owners, setOwners] = useState<UserOption[]>(location?.owners ?? []);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const updateDomesticAccount = (account: string, bankCode: string) => {
    setPaymentAccount(account);
    setPaymentBankCode(bankCode);
    const calculated = ibanFromCzechBankAccount(account, bankCode);
    if (syncIban) {
      setPaymentIban(calculated ?? '');
    } else if (calculated && calculated === normalizeIban(paymentIban)) {
      setSyncIban(true);
    }
  };

  const updateIban = (value: string) => {
    setPaymentIban(value);
    const calculated = ibanFromCzechBankAccount(paymentAccount, paymentBankCode);
    const iban = normalizeIban(value);
    setSyncIban((!!calculated && calculated === iban) || (!paymentAccount && !paymentBankCode && !iban));
  };

  const save = async () => {
    const account = paymentAccount.trim();
    const bankCode = paymentBankCode.trim();
    const iban = normalizeIban(paymentIban);
    if (Boolean(account) !== Boolean(bankCode)) {
      setFormError(t('adminLocations.accountAndBankRequired'));
      return;
    }
    if (iban && !isValidIBAN(iban)) {
      setFormError(t('adminLocations.invalidIban'));
      return;
    }
    try {
      setSaving(true);
      setFormError(null);
      const data: CreateLocationBody & Partial<OwnerInput> & { variable_symbol_code: string | null; payment_account: string | null; payment_bank_code: string | null; payment_iban: string | null } = {
        name,
        variable_symbol_code: variableSymbolCode || null,
        payment_account: account || null,
        payment_bank_code: bankCode || null,
        payment_iban: iban || null,
        ...(user?.is_content_manager ? { owner_ids: owners.map((owner) => owner.id) } : {}),
      };
      const response = location
        ? await updateLocation<{ data: { location: Location } }>(location.id, data, authRequestOptions())
        : await createLocation<{ data: { location: Location } }>(data, authRequestOptions());
      onClose();
      await onSaved(response.data.location);
    } catch (err) {
      const errors = axios.isAxiosError(err) ? err.response?.data?.errors : null;
      setFormError(errors?.variable_symbol_code
        ? t('adminLocations.codeTaken')
        : errors?.payment_account
        ? t('adminLocations.invalidAccount')
        : errors?.payment_bank_code
          ? t('adminLocations.invalidBankCode')
          : apiErrorMessage(err, t('adminLocations.saveFailed')));
    } finally {
      setSaving(false);
    }
  };

  const calculatedIban = ibanFromCzechBankAccount(paymentAccount, paymentBankCode);
  const ibanMismatch = !!calculatedIban && !!normalizeIban(paymentIban) && calculatedIban !== normalizeIban(paymentIban);

  return (
    <RightDrawer
      isOpen
      onClose={onClose}
      title={location ? t('adminLocations.edit') : t('adminLocations.add')}
      closeText={t('adminUsers.close')}
      disableClose={saving}
      ariaLabel={location ? t('adminLocations.edit') : t('adminLocations.add')}
      footer={
        <div className="d-flex justify-content-end gap-2">
          <button type="button" className="btn btn-outline-secondary" onClick={onClose} disabled={saving}>
            {t('adminUsers.cancel')}
          </button>
          <button type="button" className="btn btn-dark" onClick={save} disabled={saving || name.trim() === '' || !(/^[0-9]{2}$/.test(variableSymbolCode) || (!!location && variableSymbolCode === '')) || (!!user?.is_content_manager && owners.length === 0)}>
            {saving ? t('adminUsers.saving') : t('adminUsers.save')}
          </button>
        </div>
      }
    >
      {formError && <div className="alert alert-danger">{formError}</div>}
      <div className="mb-3">
        <label className="form-label" htmlFor="location-name">{t('adminLocations.name')}</label>
        <input id="location-name" className="form-control" value={name} onChange={(e) => setName(e.target.value)} />
      </div>
      <div className="mb-3">
        <label className="form-label" htmlFor="location-variable-symbol-code">{t('adminLocations.variableSymbolCode')}</label>
        <input id="location-variable-symbol-code" className="form-control" value={variableSymbolCode} onChange={(e) => setVariableSymbolCode(e.target.value)} inputMode="numeric" maxLength={2} aria-describedby="location-code-help" />
        <div id="location-code-help" className="form-text">{t('adminLocations.codeHelp')}</div>
      </div>
      <div className="mb-3">
        <label className="form-label" htmlFor="location-payment-account">{t('adminLocations.paymentAccount')}</label>
        <input id="location-payment-account" className="form-control" value={paymentAccount} onChange={(e) => updateDomesticAccount(e.target.value, paymentBankCode)} aria-describedby="location-payment-account-help" autoComplete="off" />
        <div id="location-payment-account-help" className="form-text">{t('adminLocations.paymentAccountHelp')}</div>
      </div>
      <div className="mb-3">
        <label className="form-label" htmlFor="location-payment-bank-code">{t('adminLocations.paymentBankCode')}</label>
        <input id="location-payment-bank-code" className="form-control" value={paymentBankCode} onChange={(e) => updateDomesticAccount(paymentAccount, e.target.value)} inputMode="numeric" autoComplete="off" />
      </div>
      <div className="mb-3">
        <label className="form-label" htmlFor="location-payment-iban">{t('adminLocations.paymentIban')}</label>
        <input id="location-payment-iban" className="form-control" value={paymentIban} onChange={(e) => updateIban(e.target.value)} autoComplete="off" />
      </div>
      {ibanMismatch && <div className="alert alert-warning" role="alert">{t('adminLocations.ibanMismatch')}</div>}
      <ContentEditorsSelector value={owners} onChange={setOwners} disabled={saving} readOnly={!user?.is_content_manager} label={t('owners.label')} emptyText={t('owners.none')} />
      {user?.is_content_manager && <div className="form-text">{t('owners.required')}</div>}
    </RightDrawer>
  );
};

export default LocationEditDrawer;
