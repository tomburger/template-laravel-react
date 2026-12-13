import React, { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import PaymentAllocations from '../components/PaymentAllocations';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import type { Payment, PaymentWithSettlements } from '../services/apiHelpers';
import { getEndpoints } from '../services/endpoints/endpoints';

const fields: (keyof Payment)[] = [
  'id', 'external_id', 'paid_at', 'paid_at_offset', 'amount', 'currency',
  'counterparty_account', 'counterparty_name', 'counterparty_bank_code',
  'counterparty_bank_name', 'constant_symbol', 'variable_symbol', 'specific_symbol',
  'user_identification', 'message', 'transaction_type', 'executed_by', 'details',
  'comment', 'counterparty_bic', 'instruction_id', 'payer_reference', 'source',
  'created_at', 'updated_at',
];

const AdminPaymentDetail: React.FC = () => {
  const { paymentId } = useParams<{ paymentId: string }>();
  const { t } = useTranslation();
  const [payment, setPayment] = useState<PaymentWithSettlements | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [refresh, setRefresh] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    const load = async () => {
      try {
        setLoading(true);
        setError(null);
        setPayment(null);
        const id = Number(paymentId);
        if (!paymentId || !/^[1-9]\d*$/.test(paymentId) || !Number.isSafeInteger(id)) {
          setError(t('adminPayments.invalidPayment'));
          return;
        }
        const response = await getEndpoints().showPaymentDetails<{ data: { payment: PaymentWithSettlements } }>(
          id,
          { ...authRequestOptions(), signal: controller.signal },
        );
        if (!controller.signal.aborted) setPayment(response.data.payment);
      } catch (err) {
        if (!controller.signal.aborted) setError(apiErrorMessage(err, t('adminPayments.detailLoadFailed')));
      } finally {
        if (!controller.signal.aborted) setLoading(false);
      }
    };

    void load();
    return () => controller.abort();
  }, [paymentId, refresh]);

  return (
    <PageLayout>
      <div className="card shadow-sm">
        <div className="card-body p-4 p-md-5">
          <p className="mb-2"><Link to="/admin/payments" className="text-decoration-none">&larr; {t('adminPayments.backToPayments')}</Link></p>
          <h1 className="h3 mb-4">{t('adminPayments.detailsTitle')}</h1>
          {error && (
            <div className="alert alert-danger" role="alert">
              {error}{' '}
              <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setRefresh((value) => value + 1)}>
                {t('home.retry')}
              </button>
            </div>
          )}
          {loading && <div role="status">{t('common.loading')}</div>}
          {payment && (
            <dl className="row mb-0">
              {fields.map((field) => (
                <React.Fragment key={field}>
                  <dt className="col-sm-4">{t(`adminPayments.columns.${field}`)}</dt>
                  <dd className="col-sm-8 text-break">{payment[field] ?? '—'}</dd>
                </React.Fragment>
              ))}
              <dt className="col-sm-4">{t('adminPayments.linkedAllocations')}</dt>
              <dd className="col-sm-8"><PaymentAllocations settlements={payment.settlements} /></dd>
            </dl>
          )}
        </div>
      </div>
    </PageLayout>
  );
};

export default AdminPaymentDetail;
