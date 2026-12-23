import React, { useEffect, useState } from 'react';
import { electronicFormatIBAN, isValidIBAN } from 'ibantools';
import { useTranslation } from 'react-i18next';
import { ibanFromCzechBankAccount, normalizeIban } from '../services/czechBankAccount';
import type { MemberAllocation } from './MemberAllocations';

type Props = {
  allocation: MemberAllocation;
  onBack: () => void;
};

const MemberPayment: React.FC<Props> = ({ allocation, onBack }) => {
  const { t, i18n } = useTranslation();
  const [qr, setQr] = useState<string | null>(null);
  const [qrError, setQrError] = useState(false);
  const iban = allocation.payment_iban ? electronicFormatIBAN(allocation.payment_iban) : null;
  const validIban = iban !== null && isValidIBAN(iban);
  const account = allocation.payment_account ?? '';
  const bankCode = allocation.payment_bank_code ?? '';
  const calculatedIban = ibanFromCzechBankAccount(account, bankCode);
  const ibanMismatch = !!iban && (!!account || !!bankCode) && calculatedIban !== normalizeIban(iban);
  const validAmount = /^\d{1,7}(?:\.\d{1,2})?$/.test(allocation.outstanding)
    && Number(allocation.outstanding) <= 9999999.99;
  const isFree = Number(allocation.amount_due) === 0;
  const isCovered = validAmount && Number(allocation.outstanding) === 0;
  const validSymbol = /^\d{1,10}$/.test(allocation.variable_symbol);
  const canPay = !isCovered && (allocation.status === 'pending' || allocation.status === 'confirmed');
  const payload = canPay && validIban && validAmount && validSymbol && !ibanMismatch
    ? `SPD*1.0*ACC:${iban}*AM:${Number(allocation.outstanding).toFixed(2)}*CC:CZK*X-VS:${allocation.variable_symbol}`
    : null;

  useEffect(() => {
    let active = true;
    setQr(null);
    setQrError(false);
    if (payload) {
      import('qrcode')
        .then(({ default: QRCode }) => QRCode.toDataURL(payload, { errorCorrectionLevel: 'M', margin: 4, width: 256 }))
        .then((url) => {
          if (active) setQr(url);
        })
        .catch((error: unknown) => {
          console.error('Failed to generate payment QR code', error);
          if (active) setQrError(true);
        });
    }
    return () => { active = false; };
  }, [payload]);

  const outstanding = validAmount
    ? new Intl.NumberFormat(i18n.language, { style: 'currency', currency: 'CZK' }).format(Number(allocation.outstanding))
    : allocation.outstanding;
  const price = new Intl.NumberFormat(i18n.language, { style: 'currency', currency: 'CZK' }).format(Number(allocation.amount_due));

  return (
    <section className="mt-4" aria-labelledby="payment-heading">
      <button type="button" className="btn btn-link p-0 mb-3" onClick={onBack}>← {t('home.backToOverview')}</button>
      <h3 id="payment-heading" className="h5">{t(isFree ? 'home.allocationDetails' : 'home.paymentDetails')}</h3>
      <p><strong>{allocation.season_name} · {allocation.location_name} · {allocation.unit_code}</strong></p>
      <dl>
        <dt>{t('adminSeasonDetail.status')}</dt>
        <dd>{t(`adminSeasonDetail.statuses.${allocation.status}`)}</dd>
        {!isFree && account && bankCode && (
          <>
            <dt>{t('home.paymentAccount')}</dt>
            <dd>{account}/{bankCode}</dd>
          </>
        )}
        {!isFree && (
          <>
            <dt>{t('home.paymentIban')}</dt>
            <dd>{iban || allocation.payment_iban || t('home.paymentIbanMissing')}</dd>
          </>
        )}
        <dt>{t('adminSeasonDetail.amountDue')}</dt>
        <dd>{price}</dd>
        {!isFree && allocation.status !== 'paid' && (
          <>
            <dt>{t('home.outstandingAmount')}</dt>
            <dd>{outstanding}</dd>
          </>
        )}
        {!isFree && (
          <>
            <dt>{t('adminSeasonDetail.variableSymbol')}</dt>
            <dd>{allocation.variable_symbol}</dd>
          </>
        )}
      </dl>
      {isFree ? (
        <div className="alert alert-info">{t('home.noPaymentRequired')}</div>
      ) : !canPay ? (
        <div className="alert alert-info">{t(allocation.status === 'paid' ? 'home.paymentAlreadyPaid' : 'home.paymentFullyCovered')}</div>
      ) : !allocation.payment_iban ? (
        <div className="alert alert-warning" role="alert">{t('home.paymentBankMissing')}</div>
      ) : ibanMismatch ? (
        <div className="alert alert-danger" role="alert">{t('home.paymentAccountMismatch')}</div>
      ) : !validIban || !validAmount || !validSymbol ? (
        <div className="alert alert-danger" role="alert">{t('home.paymentInvalid')}</div>
      ) : qrError ? (
        <div className="alert alert-danger" role="alert">{t('home.paymentQrFailed')}</div>
      ) : qr ? (
        <img src={qr} alt={t('home.paymentQrAlt')} width={256} height={256} className="img-fluid" />
      ) : (
        <div role="status">{t('common.loading')}</div>
      )}
    </section>
  );
};

export default MemberPayment;
